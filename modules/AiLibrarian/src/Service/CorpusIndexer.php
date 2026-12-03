<?php

namespace AiLibrarian\Service;

use AiLibrarian\Service\Embedding\EmbeddingProviderInterface;
use Doctrine\DBAL\Connection;
use Omeka\Api\Manager as ApiManager;
use Omeka\Api\Representation\ItemRepresentation;

/**
 * Découpe les items du corpus en extraits et calcule leur vecteur
 * d'embedding pour la recherche sémantique. Voir docs/architecture-ia.md.
 *
 * Seuls les items effectivement indexés ici sont visibles de la recherche
 * sémantique et de l'assistant IA — c'est le premier des deux niveaux de
 * cloisonnement du corpus décrits dans docs/architecture-ia.md.
 */
class CorpusIndexer
{
    /** Taille cible d'un extrait, en caractères.
     *  400 caractères ≈ 60-70 mots ≈ un paragraphe. Réduit vs les 800 initiaux
     *  pour que chaque chunk soit sémantiquement plus discriminant : un chunk
     *  trop long finit par diluer plusieurs sujets dans un seul vecteur, ce qui
     *  fait converger toutes les similarités autour d'une même valeur moyenne
     *  (~70 %). */
    private const CHUNK_SIZE = 400;

    /** Chevauchement entre deux extraits consécutifs, en caractères.
     *  Maintient un contexte de continuité entre chunks voisins sans exploser
     *  le nombre total de chunks (ratio 50/400 = 12,5 %, comme 100/800). */
    private const CHUNK_OVERLAP = 50;

    /** Nombre d'items traités par page lors d'une réindexation complète. */
    private const PAGE_SIZE = 25;

    private ApiManager $api;
    private Connection $connection;
    private EmbeddingProviderInterface $embeddingProvider;

    /** Connexion Postgres/pgvector (optionnelle). Si présente, chaque
     *  réindexation d'item synchronise aussi la table `embeddings` pgvector
     *  utilisée par la recherche vectorielle (AnswerService::vectorSearch).
     *
     *  Sans ce miroir, les nouveaux chunks vivent uniquement dans MySQL
     *  (`ai_librarian_chunk`) tandis que pgvector conserve les anciens
     *  vecteurs : la recherche continue à répondre avec l'ancien contenu
     *  jusqu'à ce qu'un sync manuel intervienne (sync_items_to_pgvector.php).
     *
     *  Cf. tâche #36. */
    private ?\PDO $pgvectorConnection;

    /** V2.0.8 — Store des syntheses doctrinales. Si injecte, chaque reindexation
     *  d'item cascade une invalidation sur les syntheses qui citaient cet item.
     *  Optionnel : null = pas d'invalidation (ex. premier import). */
    private ?SynthesisStore $synthesisStore = null;

    public function __construct(
        ApiManager $api,
        Connection $connection,
        EmbeddingProviderInterface $embeddingProvider,
        ?\PDO $pgvectorConnection = null
    ) {
        $this->api = $api;
        $this->connection = $connection;
        $this->embeddingProvider = $embeddingProvider;
        $this->pgvectorConnection = $pgvectorConnection;
    }

    /**
     * V2.0.8 — cablage optionnel du SynthesisStore. Appele depuis la factory
     *  si la table ai_librarian_synthesis est deployee ; sinon ignore.
     */
    public function setSynthesisStore(?SynthesisStore $store): void
    {
        $this->synthesisStore = $store;
    }

    /**
     * Réindexe l'intégralité du corpus. Retourne le nombre d'items traités.
     *
     * @param callable|null $progress Appelé après chaque item avec
     *   (int $processed, int $total) pour suivre l'avancement (ex. depuis
     *   le contrôleur d'administration).
     */
    public function reindexAll(?callable $progress = null): int
    {
        $total = $this->api->search('items', ['limit' => 0])->getTotalResults();
        $processed = 0;
        $page = 1;

        do {
            $response = $this->api->search('items', [
                'page' => $page,
                'per_page' => self::PAGE_SIZE,
                'sort_by' => 'id',
            ]);
            $items = $response->getContent();

            foreach ($items as $item) {
                $this->indexItem($item);
                $processed++;
                if ($progress !== null) {
                    $progress($processed, $total);
                }
            }

            $page++;
        } while (count($items) === self::PAGE_SIZE);

        return $processed;
    }

    public function reindexItemById(int $itemId): void
    {
        $item = $this->api->read('items', $itemId)->getContent();
        $this->indexItem($item);
    }

    private function indexItem(ItemRepresentation $item): void
    {
        $text = $this->extractText($item);

        // Supprime les extraits existants avant de réindexer, pour éviter
        // d'accumuler des extraits obsolètes si le contenu a été raccourci.
        $this->connection->executeStatement(
            'DELETE FROM ai_librarian_chunk WHERE item_id = :item_id',
            ['item_id' => $item->id()]
        );

        // V2.0.8 : invalidation en cascade des syntheses doctrinales.
        // Toute synthese qui citait cet item (sources_item_ids) devient
        // potentiellement obsolete puisque le contenu source a change.
        // Le dashboard admin pourra ensuite les re-valider ou les retirer.
        $this->invalidateDependentSyntheses($item->id());

        if (trim($text) === '') {
            return;
        }

        $chunks = $this->splitIntoChunks($text);
        if (empty($chunks)) {
            return;
        }

        // V2.2 - CONTEXTUAL RETRIEVAL (Anthropic Recipe).
        //  On prefixe chaque chunk avec un contexte local : titre + enseignant
        //  + date de l'etude, pour que l'embedding du chunk porte deja la
        //  provenance et que le top-K soit plus discriminant quand plusieurs
        //  etudes parlent du meme concept.
        //
        //  Le contexte est stocke avec le chunk (donc disponible au moment du
        //  rendu), et il est inclus dans le texte vectorise.
        $contextPrefix = $this->buildContextualPrefix($item);
        $chunksForEmbedding = [];
        foreach ($chunks as $c) {
            $chunksForEmbedding[] = $contextPrefix . "\n\n" . $c;
        }

        $vectors = $this->embeddingProvider->embedBatch($chunksForEmbedding);
        $providerName = $this->embeddingProvider->name();

        // Capture les chunk_id nouvellement insérés pour propager dans pgvector.
        $newChunkIds = [];
        foreach ($chunks as $index => $chunk) {
            $this->connection->executeStatement(
                'INSERT INTO ai_librarian_chunk
                    (item_id, chunk_index, content, embedding, embedding_provider, created)
                 VALUES (:item_id, :chunk_index, :content, :embedding, :embedding_provider, NOW())',
                [
                    'item_id' => $item->id(),
                    'chunk_index' => $index,
                    'content' => $chunk,
                    'embedding' => json_encode($vectors[$index]),
                    'embedding_provider' => $providerName,
                ]
            );
            $newChunkIds[$index] = (int) $this->connection->lastInsertId();
        }

        // Sync vers pgvector — sinon la recherche vectorielle continue de servir
        // les anciens vecteurs et le nouveau contenu ne remonte jamais.
        $this->syncItemToPgvector($item->id(), $newChunkIds, $vectors, $providerName);
    }

    /**
     * V2.2 - Construit un prefixe contextuel qui sera ajoute a chaque chunk
     *  avant embedding + stockage. Le prefixe porte le titre + enseignant +
     *  date detectes, pour que :
     *   - l'embedding soit discriminant entre etudes du meme sujet
     *   - au moment du retrieval, l'IA voie la provenance avant de lire le chunk
     *
     *  Format court et stable (pas de LLM, pour que le reindex soit rapide).
     */
    private function buildContextualPrefix(ItemRepresentation $item): string
    {
        $title = $item->displayTitle();
        $parts = [];
        $parts[] = '[Etude : ' . $title . ']';

        // Detection enseignant via patterns dans le titre (meme logique que
        // AnswerService::TEACHER_PATTERNS_PRIMARY)
        $titleLower = mb_strtolower($title, 'UTF-8');
        $teacher = null;
        foreach (['parminder' => 'Parminder Biant', 'biant' => 'Parminder Biant',
                  '-pb-' => 'Parminder Biant', '_pb_' => 'Parminder Biant',
                  'curtis' => 'Curtis Robinson', 'robinson' => 'Curtis Robinson',
                  '-cr-' => 'Curtis Robinson', '_cr_' => 'Curtis Robinson',
                  'blessing' => 'Blessing Noah', 'noah' => 'Blessing Noah',
                  '-bn-' => 'Blessing Noah', '_bn_' => 'Blessing Noah',
                  'terrie' => 'Terrie (enseignant historique)',
                  'tess' => 'Tess (enseignant historique)',
                  'pedro' => 'Pedro (enseignant historique)',
                  'elena' => 'Elena (enseignant historique)'] as $pat => $name) {
            if (strpos($titleLower, $pat) !== false) {
                $teacher = $name;
                break;
            }
        }
        if ($teacher) $parts[] = '[Enseignant : ' . $teacher . ']';

        // Detection date (YYYY-MM-DD au debut, format usuel des titres)
        if (preg_match('/\b(20\d{2})[-_\/](\d{2})[-_\/](\d{2})\b/', $title, $m)) {
            $parts[] = '[Date : ' . $m[1] . '-' . $m[2] . '-' . $m[3] . ']';
        } elseif (preg_match('/\b(20\d{2})\b/', $title, $m)) {
            $parts[] = '[Annee : ' . $m[1] . ']';
        }

        return implode(' ', $parts);
    }

    /**
     * V2.0.8 — Marque obsoletes toutes les syntheses qui citent $itemId.
     *  Silencieux si SynthesisStore n'est pas cable ou si la table n'existe
     *  pas encore (deploiement incremental).
     */
    private function invalidateDependentSyntheses(int $itemId): void
    {
        if ($this->synthesisStore === null) {
            return;
        }
        try {
            $ids = $this->synthesisStore->findSynthesesCitingItem($itemId);
            foreach ($ids as $synthId) {
                $this->synthesisStore->markObsolete(
                    $synthId,
                    sprintf('item #%d reindexe (CorpusIndexer)', $itemId)
                );
            }
            if (!empty($ids)) {
                error_log(sprintf(
                    '[CorpusIndexer] V2.0.8 : %d synthese(s) marquee(s) obsolete(s) suite a reindex item #%d',
                    count($ids), $itemId
                ));
            }
        } catch (\Throwable $e) {
            // Table absente ou autre : non bloquant pour l'indexation.
            error_log(sprintf(
                '[CorpusIndexer] V2.0.8 invalidation skipped for item #%d : %s',
                $itemId, $e->getMessage()
            ));
        }
    }

    /**
     * Réplique dans la table pgvector `embeddings` les chunks fraîchement
     * insérés dans MySQL. No-op si pgvector n'est pas injecté (config sans
     * VECTORS_HOST). Transactionnel : DELETE + INSERT dans une même TX pour
     * éviter que la recherche voie un état incohérent (0 chunks) le temps
     * de la mise à jour.
     *
     * @param int         $itemId
     * @param array<int, int>   $chunkIds  index → chunk_id MySQL
     * @param array<int, float[]> $vectors index → embedding
     */
    private function syncItemToPgvector(int $itemId, array $chunkIds, array $vectors, string $providerName): void
    {
        if ($this->pgvectorConnection === null) {
            return; // Config sans pgvector : la recherche tombera sur le fallback MySQL.
        }

        $this->pgvectorConnection->beginTransaction();
        try {
            $delete = $this->pgvectorConnection->prepare(
                'DELETE FROM embeddings WHERE item_id = :id'
            );
            $delete->execute(['id' => $itemId]);

            $insert = $this->pgvectorConnection->prepare(
                'INSERT INTO embeddings (chunk_id, item_id, embedding, embedding_provider)
                 VALUES (:chunk_id, :item_id, :embedding::vector, :provider)'
            );

            foreach ($chunkIds as $index => $chunkId) {
                $insert->execute([
                    'chunk_id'  => $chunkId,
                    'item_id'   => $itemId,
                    'embedding' => '[' . implode(',', $vectors[$index]) . ']',
                    'provider'  => $providerName,
                ]);
            }

            $this->pgvectorConnection->commit();
        } catch (\Throwable $e) {
            $this->pgvectorConnection->rollBack();
            // On loggue mais on ne relance pas : le chunk MySQL est valide,
            // seule la sync pgvector a échoué. Le script standalone
            // sync_items_to_pgvector.php peut rattraper au besoin.
            error_log(sprintf(
                '[CorpusIndexer] pgvector sync failed for item #%d: %s',
                $itemId, $e->getMessage()
            ));
        }
    }

    /**
     * Concatène les propriétés textuelles pertinentes de l'item (titre,
     * résumé, description/texte intégral, message clé) en un seul texte à
     * indexer, en dédupliquant les valeurs identiques et en filtrant le
     * bruit d'OCR (tables des matières, renvois de page, séquences de
     * pointillés). Adapter cette liste de propriétés si le modèle de
     * données (docs/modele-de-donnees.md) évolue.
     */
    private function extractText(ItemRepresentation $item): string
    {
        $parts = [$item->displayTitle()];
        $seen = []; // dédup exact string pour éviter abstract == description

        // bibo:content ajouté : porte le texte intégral des Fiches doctrinales
        // (import Google Drive .md) et des PDF batch (import_pdfs_batch.php).
        // Sans ce champ, la classe mvt:Fiche et tous les items importés en
        // 2026-08+ ne produisaient qu'1 chunk (le titre), rendant leur
        // contenu invisible à la recherche RAG.
        foreach (['dcterms:abstract', 'dcterms:description', 'bibo:content', 'mvt:messageCle'] as $term) {
            foreach ($item->value($term, ['all' => true]) as $value) {
                $text = (string) $value;
                // bibo:content est stocké en HTML : on strip balises + entities
                // avant le cleanText (qui suppose du texte pur).
                if ($term === 'bibo:content') {
                    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
                }
                $cleaned = $this->cleanText($text);
                if ($cleaned === '') {
                    continue;
                }
                $hash = md5($cleaned);
                if (isset($seen[$hash])) {
                    continue; // même contenu déjà pris (typiquement abstract == description)
                }
                $seen[$hash] = true;
                $parts[] = $cleaned;
            }
        }

        return implode("\n\n", array_filter($parts));
    }

    /**
     * Nettoie un texte extrait d'OCR pour améliorer la qualité sémantique
     * des chunks. Supprime les patterns de bruit typiques des PDF OCR :
     *  - lignes de table des matières « Titre .............. 12 »
     *  - renvois de page « (page 3-4) », « p. 12 », « voir page 5 »
     *  - séquences de pointillés/tirets/underscores de mise en page
     *  - lignes ne contenant que des numéros de page ou de section
     *
     * Ces éléments faisaient converger les similarités vectorielles (tous
     * les chunks d'un TOC se ressemblent) et diluaient le contenu doctrinal
     * dans le bruit typographique.
     */
    private function cleanText(string $text): string
    {
        // Chaque preg_replace peut retourner null en cas d'erreur regex
        // (typiquement chaîne trop longue qui dépasse pcre.backtrack_limit).
        // On préserve la valeur précédente si null pour éviter les warnings
        // « Passing null to parameter #3 » et une potentielle chaîne cassée.
        $safeReplace = static function (string $pattern, string $replacement, string $subject): string {
            $result = preg_replace($pattern, $replacement, $subject);
            return $result === null ? $subject : $result;
        };

        // Lignes de TOC : n'importe quoi + 4+ points/tirets/underscores + numéro final
        $text = $safeReplace('/^.*[.\-_]{4,}\s*\d+\s*$/mu', '', $text);
        // Renvois de page entre parenthèses : « (page 3-4) », « (p. 12) »
        $text = $safeReplace('/\(\s*p(?:age)?\.?\s*\d+(?:\s*[-–]\s*\d+)?\s*\)/iu', '', $text);
        // Séquences de 4+ pointillés/tirets/underscores dans une ligne
        $text = $safeReplace('/[.\-_]{4,}/u', ' ', $text);
        // Lignes ne contenant qu'un numéro de page/section
        $text = $safeReplace('/^\s*\d+\s*$/m', '', $text);
        // Normalisation des espaces (multiples → simple, retours à la ligne préservés)
        $text = $safeReplace('/[ \t]+/', ' ', $text);
        $text = $safeReplace('/\n{3,}/', "\n\n", $text);
        return trim($text);
    }

    /**
     * V2.2 - Decoupage SEMANTIQUE.
     *  On decoupe d'abord sur les marqueurs de section (lignes en MAJ, titres
     *  Markdown, double saut de ligne, bullets), on groupe en paragraphes, et
     *  on construit des chunks qui respectent la frontiere semantique naturelle.
     *  Fallback sur le decoupage caracteres si aucune structure detectee.
     *
     *  Resultat : un chunk = un paragraphe ou un petit groupe de paragraphes
     *  coherents (= une unite argumentative), pas 400 caracteres arbitraires
     *  qui coupent au milieu d'une demonstration.
     *
     * @return string[]
     */
    private function splitIntoChunks(string $text): array
    {
        // On preserve les sauts de ligne doubles (frontieres de paragraphes)
        // avant de normaliser les autres espaces.
        $text = trim($text);
        if ($text === '') return [];
        // Normalise CRLF -> LF, puis compresse espaces/tabs mais garde \n
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/[ \t]+/u', ' ', $text);
        $text = preg_replace('/\n{3,}/u', "\n\n", $text);

        $length = mb_strlen($text, 'UTF-8');
        if ($length <= self::CHUNK_SIZE) {
            return [$text];
        }

        // Phase 1 : eclate en unites semantiques (paragraphes separes par \n\n)
        $paragraphs = preg_split('/\n{2,}/u', $text);
        $paragraphs = array_values(array_filter(array_map('trim', $paragraphs), fn($p) => $p !== ''));

        // Si aucune structure de paragraphes (texte en un bloc), fallback au mode caracteres
        if (count($paragraphs) <= 1) {
            return $this->splitIntoCharChunks($text);
        }

        // Phase 2 : regroupe les paragraphes en chunks de taille cible.
        // Objectif : approche 1.5x CHUNK_SIZE pour garder des unites argumentatives
        // completes (un chunk = une sous-section, pas une phrase isolee).
        $targetSize = (int) (self::CHUNK_SIZE * 1.5);  // 600 car cible
        $maxSize = self::CHUNK_SIZE * 3;               // 1200 car max absolu

        $chunks = [];
        $current = '';
        foreach ($paragraphs as $p) {
            $pLen = mb_strlen($p, 'UTF-8');
            $curLen = mb_strlen($current, 'UTF-8');

            // Paragraphe trop grand a lui seul : on l'eclate au mode caracteres
            if ($pLen > $maxSize) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                foreach ($this->splitIntoCharChunks($p) as $sub) {
                    $chunks[] = $sub;
                }
                continue;
            }

            // Si ajouter ce paragraphe depasse la cible et qu'on a deja du contenu, flush
            if ($current !== '' && ($curLen + $pLen + 2) > $targetSize) {
                $chunks[] = $current;
                $current = $p;
            } else {
                $current = $current === '' ? $p : $current . "\n\n" . $p;
            }
        }
        if ($current !== '') {
            $chunks[] = $current;
        }

        return $chunks;
    }

    /**
     * V2.2 - Decoupage caracteres (ancien algo), utilise en fallback quand
     * aucune structure semantique n'est detectable (texte OCR brut d'un bloc).
     *
     * @return string[]
     */
    private function splitIntoCharChunks(string $text): array
    {
        $text = preg_replace('/\s+/u', ' ', trim($text));
        $length = mb_strlen($text, 'UTF-8');

        if ($length <= self::CHUNK_SIZE) {
            return [$text];
        }

        // Avance minimale à chaque itération : suffisante pour progresser
        // significativement, sinon on produit des dizaines de chunks
        // quasi-identiques qui décalent d'1 caractère à chaque tour (bug
        // observé sur les descriptions courtes riches en mots-clés).
        // Cible : ~87 % de CHUNK_SIZE (400 - 50 overlap = 350).
        $minAdvance = self::CHUNK_SIZE - self::CHUNK_OVERLAP;

        // Taille minimale d'un chunk pour être retenu — évite de produire
        // des chunks résiduels de moins de 50 caractères qui n'apportent
        // rien sémantiquement et polluent le top-K de la recherche.
        $minChunkSize = self::CHUNK_SIZE / 4;

        $chunks = [];
        $start = 0;

        while ($start < $length) {
            $chunk = mb_substr($text, $start, self::CHUNK_SIZE, 'UTF-8');

            // Évite de couper au milieu d'un mot : recule jusqu'au dernier
            // espace si l'extrait ne va pas jusqu'à la fin du texte, ET
            // uniquement si le recul reste raisonnable (au moins la moitié
            // de CHUNK_SIZE conservée) — sinon on garde le chunk complet
            // pour ne pas produire de chunks trop petits.
            if ($start + self::CHUNK_SIZE < $length) {
                $lastSpace = mb_strrpos($chunk, ' ', 0, 'UTF-8');
                if ($lastSpace !== false && $lastSpace > self::CHUNK_SIZE / 2) {
                    $chunk = mb_substr($chunk, 0, $lastSpace, 'UTF-8');
                }
            }

            $trimmed = trim($chunk);
            $chunkLen = mb_strlen($trimmed, 'UTF-8');

            // Ignore les chunks résiduels trop courts (typiquement la fin
            // du texte qui produit un chunk minuscule sans valeur).
            if ($chunkLen < $minChunkSize && $start > 0) {
                break;
            }

            if ($chunkLen > 0) {
                $chunks[] = $trimmed;
            }

            // Avance de la longueur du chunk moins l'overlap, mais AU MOINS
            // de $minAdvance caractères pour garantir un progrès net.
            // Sans ce plancher, la boucle avance parfois d'1 caractère
            // seulement quand chunkLen ≈ CHUNK_OVERLAP → boucle quasi-infinie.
            $start += max($minAdvance, mb_strlen($chunk, 'UTF-8') - self::CHUNK_OVERLAP);
        }

        return array_values(array_filter($chunks, static fn ($c) => $c !== ''));
    }
}
