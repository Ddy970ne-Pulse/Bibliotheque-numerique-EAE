#!/bin/bash
# V2.0 full install : synthesis + doctrinal phase + journal.
# A lancer depuis le container Omeka :
#   docker exec -it bibliotheque-numerique-eae-omeka-1 bash /var/www/html/modules/AiLibrarian/scripts/install_v2_full.sh

set -e
cd /var/www/html

echo "=== [1/3] install_synthesis_schema.php ==="
php modules/AiLibrarian/scripts/install_synthesis_schema.php

echo "=== [2/3] install_doctrinal_phase.php ==="
php modules/AiLibrarian/scripts/install_doctrinal_phase.php

echo "=== [3/3] install_journal_schema.php (V3) ==="
php modules/AiLibrarian/scripts/install_journal_schema.php

echo ""
echo "[OK] V2.0 complet installe :"
echo "  - ai_librarian_synthesis + audit + question_attempts"
echo "  - ai_librarian_doctrinal_phase (Post-LD actif)"
echo "  - ai_librarian_journal (V3 rollback)"
echo ""
echo "Dashboard admin : /admin/ai-librarian/synthesis"
