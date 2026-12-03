-- Ajoute la classe mvt:Etude au vocabulaire mvt (pour les transcriptions éditoriales).

START TRANSACTION;

SET @vocab_id := (SELECT id FROM vocabulary WHERE prefix = 'mvt' LIMIT 1);

INSERT INTO resource_class (owner_id, vocabulary_id, local_name, label, comment)
SELECT NULL, @vocab_id, 'Etude',
       'Étude',
       'Transcription éditoriale (depuis Whisper, reformatée en Markdown structuré puis HTML) d''une étude du mouvement : vidéo YouTube enseignée par un enseignant du mouvement.'
FROM DUAL
WHERE NOT EXISTS (
    SELECT 1 FROM resource_class
    WHERE vocabulary_id = @vocab_id AND local_name = 'Etude'
);

SET @etude_class_id := (
    SELECT id FROM resource_class
    WHERE vocabulary_id = @vocab_id AND local_name = 'Etude' LIMIT 1
);

SELECT CONCAT('OK : classe mvt:Etude, id=', @etude_class_id) AS check_class;

COMMIT;
