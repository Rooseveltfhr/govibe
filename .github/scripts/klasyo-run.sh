#!/usr/bin/env bash
# KLASYO ÉCOLE — DISCOVERY : structure du backend School (eSchool), pour préparer
# le module "Présence par QR + notifications parents/direction" (Faz 1 du projet barrière d'école).
set -uo pipefail
S="$HOME/domains/klasyo.org/public_html/school"
echo "== S existe ? =="
[ -d "$S" ] || { echo "(!) $S introuvable"; ls "$HOME/domains/klasyo.org/public_html" 2>/dev/null; exit 0; }
ls -la "$S" | head -15

DB=$(grep -E '^DB_DATABASE=' "$S/.env" 2>/dev/null | cut -d= -f2- | tr -d '"')
DU=$(grep -E '^DB_USERNAME=' "$S/.env" 2>/dev/null | cut -d= -f2- | tr -d '"')
DP=$(grep -E '^DB_PASSWORD=' "$S/.env" 2>/dev/null | cut -d= -f2- | tr -d '"')
echo "== DB school: $DB =="
q(){ mysql -u"$DU" -p"$DP" "$DB" -N -e "$1" 2>&1; }

echo
echo "########## A) Structure app Laravel ##########"
echo "-- app/Models (noms) --"
find "$S/app/Models" -maxdepth 1 -iname '*.php' 2>/dev/null | xargs -n1 basename 2>/dev/null | sort | head -60
echo "-- version Laravel (composer.json) --"
grep -A1 '"laravel/framework"' "$S/composer.json" 2>/dev/null

echo
echo "########## B) Tables clés (élèves/parents/classes/staff) ##########"
q "SHOW TABLES;" | grep -iE 'student|parent|guardian|staff|teacher|class|section|notif|setting|school|sms|email|whatsapp|qr|card|attend' | sort

echo
echo "########## C) Colonnes table élèves (si trouvée) ##########"
STU="$(q "SHOW TABLES LIKE '%student%';" | head -1)"
echo "   table élèves: ${STU:-?}"
[ -n "$STU" ] && q "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE table_schema='$DB' AND table_name='$STU' ORDER BY ordinal_position;"

echo
echo "########## D) Colonnes table parents/guardians ##########"
PAR="$(q "SHOW TABLES LIKE '%guardian%';" | head -1)"
[ -z "$PAR" ] && PAR="$(q "SHOW TABLES LIKE '%parent%';" | head -1)"
echo "   table parent: ${PAR:-?}"
[ -n "$PAR" ] && q "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE table_schema='$DB' AND table_name='$PAR' ORDER BY ordinal_position;"

echo
echo "########## E) Existe-t-il déjà présence/attendance ? ##########"
ATT="$(q "SHOW TABLES LIKE '%attend%';" | head -1)"
echo "   table attendance: ${ATT:-aucune}"
[ -n "$ATT" ] && q "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE table_schema='$DB' AND table_name='$ATT' ORDER BY ordinal_position;"

echo
echo "########## F) Existe-t-il déjà carte/QR élève ? ##########"
q "SHOW TABLES LIKE '%card%';"
q "SHOW TABLES LIKE '%qr%';"
grep -rliE "qrcode|simple-qrcode|QrCode::" "$S/app" "$S/composer.json" 2>/dev/null | head -10

echo
echo "########## G) Notifications existantes (email/SMS/WhatsApp) ##########"
q "SHOW TABLES LIKE '%notification%';"
grep -rliE "twilio|whatsapp|nexmo|vonage|africastalking|sms" "$S/config" "$S/.env" 2>/dev/null | head -10
grep -iE "MAIL_|SMS_|WHATSAPP_|TWILIO_" "$S/.env" 2>/dev/null | sed 's/=.*/=***/'

echo
echo "########## H) Rôles / utilisateurs staff (pour rôle Gardien) ##########"
q "SHOW TABLES LIKE '%role%';"
q "SELECT COLUMN_NAME, COLUMN_TYPE FROM information_schema.columns WHERE table_schema='$DB' AND table_name='users' ORDER BY ordinal_position;" 2>/dev/null | head -30
q "SELECT DISTINCT role FROM users LIMIT 20;" 2>/dev/null

echo
echo "########## I) Routes web existantes (apercu) ##########"
wc -l "$S/routes/web.php" "$S/routes/api.php" 2>/dev/null
grep -niE "qr|scan|attend|checkin|check-in" "$S/routes/web.php" "$S/routes/api.php" 2>/dev/null | head -20

echo
echo "########## J) Statut HTTP live de /school/ ##########"
curl -sSL -m 20 -o /dev/null -w '  /school/public/ -> %{http_code}\n' -A 'Mozilla/5.0 klasyo-check' "https://klasyo.org/school/public/" 2>/dev/null

echo
echo "== FIN DISCOVERY ÉCOLE =="
