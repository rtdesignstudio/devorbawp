# Migrarea de la WPML la DeVorbaWP

*English version: [migration-guide.md](migration-guide.md).*

> ## ⚠️ Fă întâi backup complet: baza de date ȘI fișierele
>
> Înainte să instalezi DeVorbaWP pe un site cu WPML, și din nou chiar înainte de import, fă un
> backup complet al bazei de date și al fișierelor și verifică faptul că îl poți restaura.
> Importul schimbă felul în care site-ul afișează limbile. Dacă ceva iese prost, **backup-ul e
> singura cale sigură înapoi**. Rulează migrarea întâi pe o copie a site-ului (staging), niciodată
> direct pe live.

Adevărul tehnic, ca să nu te sperii degeaba și nici să nu te liniștești prea devreme:

- Importul **nu șterge și nu modifică** datele WPML. Doar le citește.
- Ce editezi în DeVorbaWP după import **nu ajunge înapoi** în WPML.
- Ștergerea datelor WPML e un **pas separat și ireversibil**. Nimic nu le șterge decât dacă ceri
  asta explicit.

## Ce e suportat

- WPML 4.4 sau mai nou (versiunile mai vechi sunt refuzate).
- Formatul de URL „limbi diferite în directoare” (`/en/...`). Limbile pe domenii separate sau cu
  `?lang=` sunt refuzate.
- Fiecare limbă activă în WPML trebuie să fie o limbă cunoscută de DeVorbaWP.
- Un site simplu. Multisite e refuzat (atât importul, cât și ștergerea datelor WPML).
- Cel puțin 128 MB de memorie PHP și cel puțin 20 de secunde de timp de execuție pe cerere
  (pentru importul din admin contează valorile serverului web).
- Tabele DeVorbaWP care se pot compara cu tabelele WordPress (aceeași colaționare; vezi
  [Probleme](#probleme-paginile-traduse-răspund-cu-404-colaționarea-bazei-de-date)). Importul
  convertește singur tabelele DeVorbaWP când pornește; simularea (dry run) doar avertizează.

Verificările dinainte de import testează tot ce e mai sus. Când una eșuează, importul nu
pornește: nu se migrează niciodată pe jumătate.

DeVorbaWP însuși are nevoie de PHP 7.4+ și WordPress 6.5+. Acestea nu sunt verificări ale
importului: sunt declarate în header-ul pluginului, iar WordPress nu activează pluginul pe
versiuni mai vechi.

## Pe scurt

1. Fă backup la site-ul live, apoi o copie a lui (staging).
2. Pe copie: dezactivează WPML și toate add-on-urile WPML, apoi activează DeVorbaWP.
3. De pe copie, capturează URL-urile site-ului live, care rulează încă WPML:
   `wp devorba capture-urls --from=<url live>`. Fă asta **înainte să atingi site-ul live**. (Pe
   un site unde WPML e încă activ, folosește captura din secțiunea 3, care merge fără să
   activezi DeVorbaWP.)
4. Pe copie: importă (din WP-CLI sau din ecranul de admin).
5. Citește raportul, verifică site-ul, rezolvă ce indică raportul.
6. Treci pe live, în unul din două feluri (vezi „Trecerea pe live” mai jos):
   - muți copia migrată pe live (fără nicio pauză pe site-ul live), sau
   - repeți pașii 2 și 4 pe site-ul live, după un backup proaspăt, cu un interval cât mai scurt
     între dezactivarea WPML și pornirea importului sau cu site-ul pus după propria ta pagină de
     mentenanță.
7. După aproximativ 30 de zile, când totul merge, șterge datele WPML (opțional, ireversibil).

## 1. Backup și lucru pe o copie

Fă backup-ul complet (baza de date și fișierele) al site-ului live și păstrează-l. Apoi fă o
copie a site-ului (staging sau o copie locală) și fă tot ce urmează întâi pe copie. Abia când
copia merge, repeți migrarea pe site-ul live, din nou după un backup proaspăt.

Dacă accesul la copie e protejat cu HTTP basic auth, cererile verificării au nevoie de date de
autentificare: adaugă-le cu filtrul `devorba/import/verify_request_args` (primește argumentele
cererii și URL-ul).

### Trecerea pe live

URL-urile site-ului live trebuie capturate cât timp rulează încă WPML: fă pasul 3 primul, înainte
să schimbi ceva pe site-ul live.

Pe site-ul live, între momentul în care dezactivezi WPML și cel în care pornește importul,
site-ul nu are niciun plugin multilingv activ: URL-urile limbilor (`/en/...`) răspund cu 404, iar
vizitatorii văd conținut greșit. Pagina de mentenanță a DeVorbaWP pornește abia odată cu
importul, deci nu acoperă acest interval. Fie îl ții scurt (ai totul pregătit, dezactivezi WPML,
activezi DeVorbaWP și pornești importul imediat), fie pui site-ul după propria ta pagină de
mentenanță pe toată durata operațiunii. Dacă muți pe live copia deja migrată, eviți complet
intervalul (și un al doilea import).

## 2. Dezactivează WPML, activează DeVorbaWP

DeVorbaWP refuză să ruleze cât timp WPML (`sitepress-multilingual-cms`) e activ. Dezactivează WPML
și toate add-on-urile lui, de exemplu:

- `sitepress-multilingual-cms` și orice alt plugin al cărui folder începe cu `sitepress-` sau
  `wpml-` (String Translation, Media Translation, Translation Management...);
- `acfml` (Advanced Custom Fields Multilingual);
- `woocommerce-multilingual`;
- `ld-multilingual` (LearnDash);
- `wp-seo-multilingual` (Yoast SEO Multilingual);
- `gravityforms-multilingual`, `contact-form-7-multilingual`, `buddypress-multilingual`.

Dezactivează și add-on-urile altor pluginuri care există doar ca să le lege de WPML (de exemplu
LearnDash Multilingual, oricum i s-ar numi folderul): fără WPML nu au ce face și pot apela cod WPML
care nu mai există.

Dezactivarea nu le șterge datele: tabelele și opțiunile WPML rămân în baza de date.

Lasă active toate pluginurile care înregistrează tipuri de conținut sau taxonomii (LearnDash,
WooCommerce, pluginul tău de CPT-uri...): legăturile de traducere ale tipurilor care nu sunt
înregistrate în momentul importului sunt omise (motivul `unregistered_type`).

Apoi activează DeVorbaWP. Când în baza de date există date WPML, apare meniul **DeVorbaWP →
Import din WPML**.

## 3. Capturează URL-urile înainte de migrare

Verificarea poate compara site-ul de după import cu o listă de URL-uri capturată înainte. Așa
dovedești că nicio pagină tradusă nu și-a pierdut adresa.

```
wp devorba capture-urls --from=https://www.example.com --file=urls-before.txt
```

- `--file=<fișier>` (obligatoriu): unde se scriu URL-urile, câte unul pe rând.
- `--from=<url>`: site-ul citit. Îndreaptă-l spre **site-ul live, care rulează încă WPML**. Fără
  el, comanda citește site-ul pe care rulează.
- `--max=<url-uri>`: se oprește după atâtea URL-uri (implicit 10000).
- `--status`: cere și fiecare URL, pe rând, și scrie după el codul de stare HTTP
  (`https://www.example.com/cont/ 404`). Folosește-l când site-ul are pagini care le răspund
  vizitatorilor cu o eroare și sub WPML (o pagină pentru membri, de exemplu): verificarea le
  listează atunci separat, în loc să pice. Durează cât îi ia site-ului să răspundă o dată la fiecare URL.

URL-urile vin din sitemap-ul site-ului: `wp-sitemap.xml` (WordPress), `sitemap_index.xml` (Yoast
SEO, Rank Math) sau `sitemap.xml`; indexurile de sitemap sunt urmate doar pe același host. Sub
WPML, Yoast SEO servește câte un index de sitemap pentru fiecare limbă cu director, iar cel de la
rădăcină poate lista doar limba implicită: captura citește și `/{lang}/sitemap_index.xml` (și
`/{lang}/` cu numele fișierului sitemap-ului de la rădăcină) pentru fiecare limbă cu director și
adaugă URL-urile lor, fiecare o singură dată; o limbă fără index propriu nu e o eroare. Un
avertisment îți spune când lista poate fi parțială (s-a atins o limită sau un sitemap a eșuat).

La verificare, URL-urile se compară după cale și query (schema, host-ul, slash-ul final și
codificarea procentuală sunt ignorate; URL-urile cu caractere non-ASCII necodificate, de exemplu
chirilice, merg și ele), așa că o listă capturată pe site-ul live poate fi verificată pe o copie
aflată la altă adresă. Prima linie a fișierului (`# home: <url>`) numește adresa principală a
site-ului capturat: folderul ei e înlocuit cu folderul site-ului verificat, așa că un site dintr-un
subfolder (`/site-vechi/`) poate fi verificat pe o copie aflată în alt folder sau la rădăcină.
Păstrează linia asta când editezi fișierul; fără ea, e recunoscut doar folderul site-ului curent.
Când lista nu are această linie și niciunul dintre URL-urile ei nu e sub folderul site-ului pe care
imporți, importul te avertizează înainte să compare (WP-CLI înainte de confirmare, apoi în
jurnalul importului și al raportului): altfel fiecare URL ar fi cerut așa cum e și raportat lipsă.

**Pe un site unde WPML e încă activ.** DeVorbaWP nu poate fi activat lângă WPML, deci comenzile
lui nu există acolo. Ca să capturezi pe un astfel de site (de exemplu o copie a site-ului de
dinainte de trecere, citită prin propria ei adresă), rulează aceeași captură fără să activezi
DeVorbaWP; pluginul trebuie doar urcat:

```
wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt [<URL-ul site-ului>] [<cele mai multe URL-uri>] [status]
```

Scrie același fișier ca `capture-urls` (cu linia `# home:`). Fără URL-ul site-ului, citește
site-ul pe care rulează. Cuvântul `status`, pus ultimul, face ce face `--status`.

**Când sitemap-ul nu dă niciun URL.** O captură care nu găsește niciun URL se oprește cu un
avertisment și codul de ieșire 1 și nu scrie fișierul: nu există sitemap, e gol, sau pluginul de
sitemap răspunde cu indexul pentru fiecare dintre sitemap-urile lui (pluginul unui site-pilot
făcea asta; captura raporta „0 URL-uri” ca reușită). Atunci fă lista din baza de date, pe copia
unde WPML încă rulează:

```
wp eval-file wp-content/plugins/devorbawp/includes/cli/capture-urls.php urls-before.txt from-db [<cele mai multe URL-uri>] [status]
```

Listează, pentru fiecare limbă activă în WPML, pagina ei principală (cum o leagă WPML, și
`/{lang}/`, pe care WPML o poate redirecționa: verificarea se așteaptă la asta), articolele și
paginile ei publicate ale tipurilor de conținut publice și categoriile și termenii ei, inclusiv cei
fără articole (și arhivele lor răspund), arhivele tipurilor de conținut care au arhivă și pagina
articolelor (toate, în fiecare limbă: WPML le răspunde și fără articole în acea limbă) și arhivele
autorilor articolelor publicate; apoi, în limba implicită, articolele publicate ale tipurilor de conținut publice pe
care WPML nu le traduce (ale unui plugin de chestionare, de exemplu) și termenii, inclusiv cei fără
articole, ai taxonomiilor publice pe care WPML nu le traduce.
Folosește funcțiile de permalink ale WPML, deci sunt adresele pe care le servește WPML, fiecare o
singură dată (cu și fără bară la final contează ca una). Doar citește baza
de date. (`wp devorba capture-urls --from-db`, pe un site cu DeVorbaWP activ, nu poate face asta,
pentru că acolo WPML nu rulează niciodată: afișează comanda de mai sus.)

## 4. Importul

Importul are două uși de intrare, care fac aceiași pași cu aceeași stare salvată: WP-CLI și
ecranul din admin. Rulează în loturi, în ordinea aceasta:

1. **Setări:** limbile active, limba implicită, tipurile de conținut și taxonomiile traductibile,
   opțiunile de sincronizare, modurile câmpurilor custom (`custom_fields_translation`; doar
   pentru cheile care nu sunt câmpuri ACF), slug-urile traduse ale tipurilor de conținut și ale
   taxonomiilor, hreflang, limba widgeturilor clasice, opțiunea selectorului „ascunde traducerile
   lipsă”, șablonul selectorului (dropdown-ul vechi al WPML devine dropdown, orice altceva
   devine listă) și **limbile ascunse**: o limbă ascunsă în WPML rămâne activă și ascunsă (vezi
   „Limbi ascunse” în secțiunea 5). Trei setări sunt puse așa cum se comporta WPML și apar în
   rularea de probă la „Setări puse de import” și în raport: conținutul netradus e redirecționat
   spre limba implicită (vezi „Conținutul netradus” în secțiunea 5); cu ACFML, completarea
   opțiunilor ACF din limba implicită e oprită și paginile de opțiuni ACF citesc valorile proprii
   ale fiecărei limbi (vezi „Opțiunile ACF și ACFML”); iar limba
   site-ului, dacă e goală, devine localizarea limbii implicite (vezi „Limba site-ului”).
2. **Legăturile de traducere** ale articolelor și termenilor (`icl_translations`): pagini,
   articole, tipuri de conținut custom, categorii, etichete, taxonomii custom, meniuri, meniuri de
   navigare din blocuri, formulare Contact Form 7 și fișiere media, așa cum le-a legat WPML.
   Fiecare grup de traduceri primește exact un original: membrul în limba implicită, altfel
   membrul pe care WPML îl avea drept original (cel cu ID-ul cel mai mic, dacă sunt mai mulți).
   Apoi **selectoarele de limbă din meniuri** ale WPML (WPML → Languages, „Menu language
   switcher”) devin elemente de selector DeVorbaWP (un link custom spre `#devorba-switcher`) în
   fiecare dintre acele meniuri și în traducerile lor, primul sau ultimul, cum le punea WPML;
   primul meniu cu selector decide cum arată selectorul (drapele, nume, limba curentă, listă sau
   dropdown). Elementele de selector WPML deja salvate într-un meniu merg așa cum sunt. Cu
   compatibilitatea WPML pornită, pe un site migrat limbile acestor selectoare păstrează clasele
   selectorului de meniu WPML (`wpml-ls-item`, `wpml-ls-menu-item`, `wpml-ls-item-{cod}`,
   `wpml-ls-current-language`, `wpml-ls-first-item`, `wpml-ls-last-item`), așa că CSS-ul temei
   scris pentru ele (un submeniu arătat la hover, de exemplu) merge în continuare. Celelalte
   locuri unde WPML arăta un selector (zone de widgeturi, footer-ul, linkurile spre traducerile
   articolului, widgeturile de limbă WPML, shortcode-uri în articole, blocurile de selector WPML
   din articole, șabloane și meniurile de navigare) nu pot fi convertite:
   raportul le listează, ca să le refaci de mână. Fiecare element creat poartă marcajul
   importului: un lot rulat din nou nu-l adaugă a doua oară, iar o anulare îl șterge.
3. **Modurile câmpurilor ACF:** preferința ACFML (`wpml_cf_preferences`) a fiecărui grup de
   câmpuri salvat în baza de date devine modul de traducere DeVorbaWP al câmpului. Grupurile din
   `acf-json` sau din PHP nu se modifică; cât timp stratul de compatibilitate WPML e pornit
   (implicit după import), preferința lor ACFML e citită în continuare. Paginile de opțiuni ACF
   rămân pe loc: ACFML le salvează deja ca `options_{lang}`, iar DeVorbaWP le citește așa.
   Rularea de probă numără aceste câmpuri la fel ca importul: actualizate cu modul lor din WPML,
   care își păstrează modul propriu, și locale (`acf-json` sau PHP, și atunci când o copie e
   salvată în baza de date: ACF o folosește pe cea locală), lăsate pe varianta de rezervă a
   compatibilității. Rândul ei „Nume ACF din setările de câmpuri custom ale WPML” numără altceva: numele pe care WPML
   le are printre câmpurile custom și care sunt câmpuri ACF (nu se importă drept câmpuri custom,
   modul lor vine din setările câmpului).
4. **Textele (string-urile):** textele WPML cu cel puțin o traducere finalizată și nevidă,
   împreună cu traducerile respective. Textele pluginurilor și temelor care nu sunt instalate
   sunt omise (vezi „Textele pluginurilor și temelor care lipsesc” în secțiunea 5).
5. **Verificarea** (vezi secțiunea 5).

Importul înlocuiește limbile, setările, legăturile de traducere și textele DeVorbaWP ale
site-ului. La final, site-ul e marcat ca migrat (`devorba_migrated_at`) și importul refuză să mai
ruleze, ca să nu suprascrie niciodată ce ai editat în DeVorbaWP. Se poate reîncepe de la zero
(`--reset` sau „Avansat: reia de la zero” în admin), cu același avertisment și aceleași
confirmări: se pierde tot ce ai editat în DeVorbaWP de la migrare. Resetarea și noul import
pornesc împreună: dacă pornirea eșuează înainte să schimbe ceva, site-ul rămâne migrat, cu
raportul lui. Cât timp rulează noul import, se păstrează o copie a tabelelor DeVorbaWP (`…_bak`):
dacă anulezi noul import, migrarea anterioară e pusă la loc (legăturile de traducere, textele,
setările și raportul), iar site-ul rămâne migrat. Când noul import se încheie, copia se șterge.

Importul golește textele DeVorbaWP înainte să le importe pe cele din WPML. Când se termină (și când
e anulat), textele proprii ale site-ului se înregistrează din nou în ecranul Texte: titlul
site-ului, sloganul, textele de admin declarate de fișierele `wpml-config.xml` și titlurile
widgeturilor. Cele pe care WPML le avea traduse vin cu traducerile lor; celelalte rămân de tradus.

Se traduc și textele de admin pe care site-ul le-a înregistrat de mână în String Translation din
WPML (un theme mod, cum e textul din subsol, opțiunea unui plugin), fără să le declare vreun
`wpml-config.xml`: importul citește lista lor din WPML (`_icl_admin_option_names`) și o păstrează ca
declarații de texte de admin ale DeVorbaWP (opțiunea `devorba_admin_texts_imported`, adăugată la
cele din fișierele `wpml-config.xml` și păstrată la actualizări), așa că pe site se văd traducerile
lor importate. Simularea și raportul le listează pe opțiuni. Ca să nu le mai traduci, șterge acea
opțiune (`wp option delete devorba_admin_texts_imported`); un import nou o scrie din nou din lista
WPML.

### WooCommerce

Ține WooCommerce activ în timpul importului. Legăturile de traducere ale produselor, variațiilor,
categoriilor și etichetelor de produs și ale atributelor globale (`pa_*`) se importă ca la orice
alt tip. WooCommerce Multilingual ținea un stoc pentru fiecare traducere; DeVorbaWP are un singur
stoc pe grup de traduceri. Așa că, după import, DeVorbaWP trece prin produsele importate în
fundal (la următoarele pagini din admin, în cron sau WP-CLI, niciodată pe paginile vizitatorilor):

- pune stocul fiecărui produs și al traducerilor lui la cea mai mică valoare din grup, ca să nu
  vinzi mai mult decât ai pe stoc; valorile vechi rămân în câmpul `_devorba_stock_before_align`,
  iar un aviz în admin listează produsele schimbate;
- creează variațiile care lipsesc pe traducerile produselor variabile și le leagă de cele ale
  originalului;
- recalculează cifrele recenziilor pentru fiecare grup.

Din 0.8.0, traducerea magazinului are un comutator (**DeVorbaWP → Setări → Integrări**, „Tradu
magazinul WooCommerce”; `wp devorba integration woocommerce on|off|status`), oprit implicit. Când
importul găsește produse traduse (WooCommerce Multilingual), pornește comutatorul imediat ce
traducerile sunt importate: verificarea ia și magazinul în eșantion, iar lucrul de mai sus intră
în coadă. Dacă anulezi importul, comutatorul se oprește la loc. Fără produse traduse, comutatorul
rămâne oprit: pornește-l tu dacă vrei magazinul tradus (administratorii văd o ofertă în admin).
Oprit, nu se șterge nimic, dar magazinul arată produsele din toate limbile amestecate, iar
vânzările și modificările nu se sincronizează între limbi; la repornire, stocul se aliniază la cel
mai mic din fiecare grup și produsele se resincronizează.

**Resincronizează produsele** (Setări → Avansat) e acolo dacă vrei să copiezi deodată câmpurile
comune ale fiecărui original pe traducerile lui. Limba comenzilor existente (meta-ul de comandă
al WooCommerce Multilingual) nu se importă: comenzile acelea folosesc limba implicită. Mai multe
valute și setările proprii WooCommerce Multilingual nu se migrează.

### Mentenanța

Implicit, cât timp se importă datele, vizitatorii văd o pagină de mentenanță (HTTP 503 cu
`Retry-After: 300`). Utilizatorii cu permisiunea `manage_options` (administratorii) văd site-ul în
continuare. Pagina de mentenanță se scoate singură:

- când pornește verificarea (datele sunt la locul lor, iar verificarea URL-urilor poate dura);
- la final, la anulare și când un pas eșuează;
- după două ore fără activitate de import.

Nu se scrie niciun fișier (niciun `.maintenance`), așa că nimic nu te poate bloca pe dinafară.

Pentru că administratorii văd site-ul normal, DeVorbaWP le amintește: cât timp mentenanța e
pornită sau un import e început și neterminat, fiecare ecran de admin arată o notificare cu un link
spre ecranul de import (mentenanța e pornită; importul e în curs sau s-a întrerupt la un pas; sau
un pas a eșuat, iar atunci vizitatorii văd un site importat pe jumătate până alegi **Reîncearcă**
sau **Anulează importul**). Pe site, bara de admin arată „Mentenanța e pornită” cât timp e pornită.

### Din WP-CLI

Întâi rularea de probă: verificările și analiza, fără să se scrie nimic.

```
wp devorba import-wpml --dry-run
```

Apoi importul:

```
wp devorba import-wpml --compare-urls=urls-before.txt
```

| Opțiune | Ce face |
|---|---|
| `--dry-run` | Rulează doar verificările și analiza. Nu se scrie nimic. |
| `--batch=<rânduri>` | Rânduri pe lot (implicit 1000, cel mult 2000). |
| `--no-maintenance` | Lasă site-ul deschis vizitatorilor în timpul importului (mentenanța e pornită implicit). |
| `--compare-urls=<fișier>` | URL-urile capturate înainte de migrare; verificarea le controlează pe fiecare. |
| `--reset` | Permite un import nou pe un site migrat (cere o confirmare separată). |
| `--all-string-domains` | Importă și textele pluginurilor și temelor care nu sunt instalate pe acest site. |
| `--yes` | Răspunde „da” la confirmări. |

Comanda rulează verificările, îți cere să confirmi că ai făcut backup, apoi arată o bară de
progres și jurnalul, iar la final afișează raportul. Coduri de ieșire:

- `0`: importul s-a încheiat și verificarea a trecut;
- `1`: eșuat sau refuzat (o verificare blocantă, o eroare de citire, un pas eșuat). Site-ul nu e
  marcat ca migrat;
- `2`: importul s-a încheiat, dar verificarea a găsit probleme: citește raportul.

Un import întrerupt (terminal închis, o cădere) se reia rulând din nou aceeași comandă, fără
`--reset`. Dă din nou `--compare-urls` când reiei: lista e preluată cât timp verificarea n-a
început (mai târziu, comanda o refuză: ruleaz-o fără `--compare-urls`). Nimic nu se dublează: fiecare scriere e un upsert, iar poziția avansează doar după ce
un lot reușește. Un lock împiedică rularea simultană a două loturi (inclusiv din admin și din
CLI); expiră după cinci minute fără activitate. Ca să anulezi un import în desfășurare, folosește
butonul **Anulează importul** din ecranul de admin. Un import anulat lasă site-ul nemigrat, în
afară de cazul în care înlocuia o migrare anterioară, care e pusă la loc. Cât
timp un lot ține lock-ul (sau timp de 5 minute după ce un lot s-a oprit brusc, de exemplu un
proces omorât), anularea îți cere să încerci din nou peste câteva minute (lock-ul expiră după 5
minute).

### Din admin

Deschide **DeVorbaWP → Import din WPML** (doar pentru administratori). Ecranul are patru părți:

1. **Avertismentul.** Citește-l.
2. **Verificări înainte de import.** Fiecare verificare e marcată cu ✓ (trecută), ✗ (blochează
   importul) sau ! (un avertisment care nu îl blochează, cum e verificarea temei din secțiunea 6).
3. **Analiză (rulare de probă).** Obligatorie: arată ce se va importa, pe tipuri și limbi, și ce
   nu se va importa și de ce. Nu se scrie nimic. Importul poate porni doar într-o oră de la
   propria ta analiză.
4. **Pornește importul.** Bifează „Am făcut backup la baza de date și la fișiere”, scrie `IMPORT`
   cu majuscule, lasă bifată căsuța de mentenanță (sau debifeaz-o ca să rămână site-ul deschis)
   și, opțional, alege fișierul de URL-uri de la `capture-urls` (un fișier text, cel mult 2 MB și
   50.000 de rânduri).

Importul rulează în loturi mici, trimise din browser (200 de rânduri pe lot). Ține tab-ul
deschis. Dacă se închide sau cade conexiunea, progresul e salvat: când revii, ecranul arată unde
s-a oprit importul și oferă **Continuă**. **Reîncearcă** continuă după o eroare. **Anulează
importul** șterge datele DeVorbaWP importate până atunci (legături de traducere, texte) și
restaurează setările DeVorbaWP de dinainte de import; datele WPML nu sunt atinse. Rămân două chei
mici, citite doar de DeVorbaWP: `devorba_lang` (limba), adăugată widgeturilor care aveau o limbă în
WPML, și `devorba_translate` (modul de traducere), adăugată în setările câmpurilor ACF.

La final, ecranul afișează raportul; **Descarcă raportul (JSON)** îl salvează.

După ce importul s-a încheiat, **Import din WPML** iese din meniul DeVorbaWP. Ecranul
**DeVorbaWP → Prezentare** arată apoi când a fost migrat site-ul și dacă verificarea a trecut;
**Vezi raportul** deschide din nou ecranul de import (raportul, reluarea de la zero și ștergerea
datelor WPML din secțiunea 9). Limbile și setările importate sunt în **DeVorbaWP → Setări**
(secțiunile Limbi, Conținut, Câmpuri, Sincronizare, Selector de limbă și Avansat), iar textele
importate în **DeVorbaWP → Texte**.

## 5. Cum citești raportul

Raportul e scris în limba interfeței. Începe cu `Verificare: trecută.` sau `Verificare: s-au
găsit probleme.` (în engleză: `Verification: passed.` / `Verification: problems found.`), apoi:

- **Legăturile de traducere:** câte s-au importat, câte grupuri au primit un original nou
  („surse normalizate”) și rândurile **omise**, pe motive:
  - `missing`: articolul sau termenul nu mai există (rânduri orfane lăsate de WPML după ștergeri);
  - `unregistered_type`: tipul de conținut sau taxonomia nu e înregistrată pe acest site (un
    plugin e inactiv sau a fost șters);
  - `inactive_language`: limba nu e activă în WPML;
  - `type_mismatch`: WPML a înregistrat elementul cu alt tip de conținut sau altă taxonomie decât
    are acum;
  - `mixed_types`: un grup WPML amesteca tipuri de elemente; se păstrează tipul majoritar, ceilalți
    membri sunt omiși.
- **Câmpurile ACF:** actualizate cu modul lor din WPML, păstrate (câmpuri care aveau deja modul
  lor), locale (`acf-json` sau PHP) lăsate pe varianta de rezervă a compatibilității; aceleași
  numere ca în rularea de probă.
- **Textele:** textele și traducerile importate și cele omise: `wordpress` (contextul `WordPress`
  al WPML; traducerile de slug-uri din el se importă odată cu setările), `acf_field_group`
  (etichetele grupurilor de câmpuri ACF), `gutenberg` și `package` (pachete de texte),
  `inactive_language`, `invalid` (fără domeniu, nume sau limbă), `too_long` (domeniu, context
  sau nume de peste 190 de caractere), `missing_domain` (domeniul de text nu se potrivește cu
  niciun plugin sau temă instalată). Urmează domeniile omise, câte unul pe rând, cu numărul lor
  (vezi „Textele pluginurilor și temelor care lipsesc” mai jos).
- **Limbile ascunse:** limbile care rămân ascunse, când WPML a ascuns unele.
- **Setări puse cum se comporta WPML:** conținutul netradus e redirecționat; completarea
  opțiunilor ACF din limba implicită e oprită și paginile de opțiuni ACF citesc valorile proprii
  ale fiecărei limbi (cu ACFML); limba site-ului care a fost setată și
  dacă pachetul ei de limbă WordPress e instalat.
- **Selectoarele de limbă:** meniurile care au primit un element de selector, elementele de
  selector WPML păstrate în meniuri și locurile de refăcut de mână.
- **Pluginurile SEO:** avertismentul din „Pluginuri SEO” mai jos, când unul e activ.
- **Legăturile (așteptate / importate)**, pe tip de element și limbă. „Așteptate” înseamnă
  rândurile WPML minus cele omise; orice diferență e marcată `mismatch` și pică verificarea.
  „Importate” înseamnă rândurile grupurilor scrise de import: articolele și termenii creați pe
  site cât timp rula importul (de un editor) nu se numără și apar ca legături în plus (informativ).
- **Textele (așteptate / importate)** și **slug-urile traduse (WPML / importate)**. Textele
  importate sunt cele scrise de import; textele înregistrate de teme și pluginuri cât timp rula
  importul (o fac la fiecare cerere) apar ca texte în plus (informativ, nu pică verificarea).
- **URL-urile care răspund cu 200:** până la 50 de elemente publicate alese aleatoriu pe fiecare
  limbă (articole, pagini, termeni) sunt cerute pe acest site. Fiecare trebuie să răspundă el
  însuși cu 200; un URL canonic care redirecționează apare în listă cu codul lui. Un URL care
  trimite vizitatorii printr-o redirecționare temporară (302, 303, 307) la o pagină în aceeași
  limbă care răspunde cu 200, cum fac pluginurile de cursuri și de abonamente, e numărat separat
  și nu e o problemă, în afară de cazul în care toate duc la o singură pagină și nicio alta nu
  răspunde cu 200 (una „în curând” sau de autentificare: nu s-a verificat nimic). O limbă care
  are elemente publicate, dar din care nu iese niciun URL de verificat, e marcată ca neverificată
  și pică verificarea. O limbă ascunsă nu e cerută (vizitatorii ei sunt redirecționați la limba
  implicită): rândul ei spune că e o limbă ascunsă, necerută.
- **Erorile bazei de date din timpul verificării:** orice interogare a verificării care a eșuat,
  cu mesajul bazei de date. Orice eroare pică verificarea (o interogare eșuată nu întoarce
  rânduri, ceea ce nu trebuie să treacă drept „nimic de verificat”).
- O listă de URL-uri dată, dar necomparată (sau comparată doar în parte), apare în raport și
  pică verificarea. O listă sau o stare a importului pe care baza de date refuză să le salveze
  oprește importul cu eroarea bazei de date, în loc să meargă mai departe fără ele.
- **Erorile bazei de date venite din alt cod** (de exemplu, alt plugin) apar și ele, dar nu pică
  verificarea.
- Cu o listă de URL-uri de la `capture-urls`:
  - **Lipsă (404/410):** URL-uri ale site-ului vechi care nu mai există. Asta costă SEO: rezolvă-le
    pe fiecare (un slug, o legătură de traducere lipsă, o redirecționare);
  - **Alte coduri de stare**, de exemplu 500 sau o redirecționare spre alt host;
  - **Aceeași eroare ca înainte de migrare:** URL-uri care răspund cu eroarea pe care rândul lor
    din listă spune că o dădeau și cu WPML (404 și 410 contează ca una). Nu pică verificarea.
    Lista are codurile când a fost capturată cu `--status`; poți adăuga și de mână unul, după un
    spațiu, la sfârșitul rândului;
  - **Redirecționează spre limba implicită (netraduse):** URL-uri ale altei limbi care acum
    redirecționează spre limba implicită, pentru că acel conținut nu e tradus în ea (de exemplu
    `/ru/`, când pagina principală nu are traducere în rusă). Apar separat, cu destinația lor, și
    nu pică verificarea. WPML poate să fi răspuns la unele cu o pagină (arhiva unei categorii
    netraduse sub `/en/`, cu articole din limba implicită): o listă de la `capture-urls` spune
    asta doar cu `--status`. Când un rând al listei se termină cu codul de stare primit cu WPML
    (`https://www.example.com/ru/ 301`, ca în exportul unui crawler), URL-urile pe care și WPML le
    redirecționa sunt marcate „(ca la WPML)”, iar când toate sunt așa, titlul e
    „Redirecționează spre limba implicită (netraduse, ca la WPML)”;
  - **Redirecționate pe acest site:** URL-uri care merg încă printr-o redirecționare pe același
    host (cel mult 3 pași), cu URL-ul final. Informativ, nu pică verificarea;
  - **Omise, limba lor e ascunsă:** URL-urile de sub prefixul unei limbi ascunse (de exemplu
    `/ru/...`) nu sunt cerute, pentru că vizitatorii sunt redirecționați. Apar în listă și nu pică
    verificarea;
  - **În sitemap acum, dar nu și în listă:** URL-uri noi. Informativ.
- **Jurnalul:** ultimele operații (și avertismentul despre o listă de URL-uri fără linia
  `# home:`, când a fost cazul).

Verificarea trece când numerele legăturilor și ale textelor se potrivesc, nicio interogare a
bazei de date n-a eșuat, fiecare limbă cu elemente publicate are un eșantion și fiecare URL din
eșantion răspunde cu 200 (sau e redirecționat cum e descris mai sus), iar lista de URL-uri (când e dată) a fost comparată toată, fără URL-uri
lipsă sau cu alt cod (în afară de cele care dădeau aceeași eroare și cu WPML). Limbile ascunse sunt lăsate pe dinafară la ambele controale.

**Apoi testează site-ul ca utilizator autentificat.** Verificarea cere paginile ca vizitator
anonim: o pagină care cere autentificare (cursuri, teste, contul, finalizarea comenzii) îi răspunde
cu o redirecționare, deci o eroare pe care o văd doar utilizatorii autentificați nu se observă.
Intră cu un cont de utilizator obișnuit și deschide câte o pagină de fiecare fel, în fiecare limbă.

### Limbi ascunse

WPML poate ține o limbă activă, dar ascunsă (WPML → Languages, „Hidden languages”). DeVorbaWP face
la fel, iar importul păstrează setarea WPML:

- un vizitator care cere un URL într-o limbă ascunsă e trimis (302) la traducerea paginii în
  limba implicită, altfel la arhiva în limba implicită, altfel la prima pagină în limba implicită;
- limba lipsește din selector pentru vizitatori și, pentru toată lumea, din linkurile hreflang și
  din sitemap-ul WordPress (`/wp-sitemap.xml`);
- utilizatorii logați care pot edita articole îi deschid în continuare paginile, cu
  `noindex, nofollow` și o etichetă în bara de admin, ca să pregătească limba înainte s-o arate.
  `noindex, nofollow` e pus în meta robots, într-un header HTTP `X-Robots-Tag` și în filtrele
  robots ale All in One SEO, Yoast SEO și Rank Math: un plugin SEO care înlocuiește meta robots
  (All in One SEO scoate filtrele `wp_robots` ale WordPress) nu-l pierde.

O schimbi pe rândul limbii din **DeVorbaWP → Setări → Limbi** („Ascunsă pentru vizitatori”) sau cu
`wp devorba language hide <cod>` și `wp devorba language show <cod>` (`wp devorba language list`
listează limbile active și pe cele ascunse).

Limite:

- un cache de pagini umplut înainte să ascunzi limba îi servește în continuare paginile: golește-l
  după ce ascunzi o limbă;
- cererile REST și AJAX nu sunt blocate: conținutul rămâne citibil acolo;
- sitemap-urile All in One SEO și SEOPress pot lista în continuare URL-uri din limbile ascunse; cele
  ale WordPress, Yoast SEO și Rank Math le lasă pe dinafară;
- redirecționarea nu păstrează query string-ul URL-ului.

### Conținutul netradus

Cu WPML, o adresă în altă limbă al cărei conținut există doar în limba implicită (`/ru/despre/`
pentru o pagină doar în română) redirecționează spre pagina în limba implicită, iar pagina
principală a unei limbi în care prima pagină statică nu e tradusă (`/ru/`) redirecționează spre
pagina principală a site-ului. DeVorbaWP face la fel cu **DeVorbaWP → Setări → Avansat →
Conținutul netradus** pus pe **Redirecționează spre limba implicită** (`untranslated: redirect`),
pe care îl pune importul:

- o adresă „negăsită” sub prefixul altei limbi e căutată în limba implicită (calea unei pagini, un
  articol sau un tip de conținut custom, arhiva unei categorii sau a unui termen). Dacă e un
  element publicat, vizitatorul primește un 301 spre traducerea lui în limba cerută, când are una
  sub alt slug (`/ru/despre/` → `/ru/o-nas/`), altfel spre elementul însuși (`/despre/`). Parametrii
  din adresă se păstrează;
- `/ru/` răspunde cu 301 spre pagina principală cât timp prima pagină statică nu are o traducere
  publicată în rusă (cu ultimele articole pe prima pagină, `/ru/` e o listă reală și rămâne);
- pagina de articole (Setări → Citire) e o pagină ca oricare alta: `/ru/noutati/` răspunde cu 301
  spre `/noutati/` cât timp pagina nu are o traducere în rusă. WPML răspundea acolo cu 200 și arăta
  doar articolele în rusă, adică o listă goală dacă nu există niciunul. Dacă site-ul are articole în
  limba respectivă, tradu pagina de articole, ca ele să aibă lista lor;
- limbile ascunse își păstrează redirecționarea lor (pentru vizitatori), iar fluxurile RSS, API-ul
  REST și adminul nu sunt redirecționate niciodată. Paginile obișnuite nu costă nimic: căutarea
  rulează doar la o adresă „negăsită” sub prefixul unei limbi.

Cealaltă variantă, **Arată „Nu a fost găsit”** (`404`), e implicită pe site-urile noi și e
comportamentul versiunilor de dinainte. În ambele moduri, linkurile hreflang și selectorul de limbă
de pe pagina principală lasă pe dinafară o limbă care nu are traducerea primei pagini statice:
`/ru/` nu e anunțată ca pagina principală în rusă (selectorul sare peste limbă cu „ascunde
traducerile lipsă”, altfel duce la pagina ei principală, ca la orice pagină netradusă; limba în care
se citește apare mereu, ca element curent).

### Ajustarea ID-urilor

Setarea WPML **Adjust IDs for multilingual functionality** (`auto_adjust_ids`, pornită implicit)
face ca un cod de temă care numește un ID fix de articol sau de termen să meargă în fiecare limbă:
pe `/en/`, `wp_get_recent_posts( array( 'category' => 1 ) )` arată articolele traducerii în engleză
a categoriei 1. Importul o preia ca **DeVorbaWP → Setări → Avansat → Potrivește linkurile și
ID-urile la limba curentă** (`adjust_ids`), iar rularea de probă și raportul spun dacă e pornită.
Un site importat cu un DeVorbaWP mai vechi (de dinainte de această setare) primește valoarea din
WPML la actualizarea pluginului, cât timp setările WPML sunt încă în baza de date.

Cu ea pornită, pe site (paginile publice și AJAX), un element din altă limbă numit prin ID-ul lui
dă traducerea lui în limba în care se citește:

- linkurile: `get_permalink()`, `get_term_link()` și linkurile din valorile ACF `url`, `link`,
  `wysiwyg` și `textarea`;
- argumentele oricărei interogări în afară de cea principală a paginii (`WP_Query`, `get_posts()`,
  `wp_get_recent_posts()`, `get_pages()`): ID-urile de termeni din `cat`/`category`,
  `category__in`, `category__and`, `category__not_in`, `tag_id`, `tag__in`, `tag__and`,
  `tag__not_in` și din clauzele `tax_query` după `term_id` sau `term_taxonomy_id`; ID-urile de
  articole din `p`, `page_id`, `post__in`, `post__not_in`, `post_parent`, `post_parent__in`,
  `post_parent__not_in`;
- termenii citiți după ID: `get_term()`, `get_category()`, `get_term_by( 'id' )` și termenii din
  `get_the_terms()` (deci `get_the_category()`, `get_the_tags()`, `the_terms()`) și `get_terms()`
  (cu argumentele `include`, `exclude`, `exclude_tree`, `child_of` și `parent`);
- valorile ACF `relationship`, `post_object`, `page_link` și `taxonomy`.

Un ID fără traducere în acea limbă rămâne cum e, la fel un articol a cărui traducere nu e vizibilă
vizitatorilor (o ciornă). Ce nu acoperă, ca și WPML: articolele citite direct după ID
(`get_post( 12 )`, `get_the_title( 12 )` arată chiar articolul 12), slug-urile (`category_name`, un
`tax_query` după slug, de care se ocupă separat compatibilitatea WPML), fișierele media și
interogarea principală a paginii (o decide adresa). Spre deosebire de WPML, nimic nu se ajustează
în admin, în API-ul REST, în cron, în WP-CLI sau XML-RPC (codul care salvează trebuie să primească
ID-urile date), nici într-un formular ACF pe site (`acf_form()`), ale cărui valori se salvează
înapoi. Oprește setarea dacă o temă așteaptă, în fiecare limbă, exact ID-urile pe care le numește.

O diferență față de ajustarea WPML: `wp_get_post_terms()` și `wp_get_object_terms()` dau termenii
salvați ai articolului. WordPress (și pluginurile) păstrează în cache ce întorc ele pe articol, nu
pe limbă (`has_term()`, `in_category()`, termenii unei bucle), așa că un rezultat ajustat ar ajunge
în caseta de etichete din admin și ar fi salvat pe articol. Folosește `get_the_terms()` (ajustat)
sau mapează un ID cu `apply_filters( 'wpml_object_id', $term_id, 'category', true )`. Așa că
termenii din altă limbă atașați unui articol (o nepotrivire în date pe care o poate lăsa WPML) apar
așa cum sunt salvați când tema îi citește cu `wp_get_post_terms()`: corectează tema, cu
`get_the_terms()`, sau datele (atașează termenii din limba articolului).

Un termen din altă limbă fără traducere în limba citită nu se potrivește cu niciun articol acolo unde
o interogare îl include: `wp_get_recent_posts( [ 'category' => 43 ] )` pe `/en/`, cu categoria 43
doar în română, nu dă nimic, ca și WPML (al cărui filtru de limbă nu-i lasă niciun articol).
Excluderile (`-43`, `category__not_in`, o clauză `NOT IN`) păstrează termenul. O pagină în limba
implicită nu face nicio interogare în plus cu setarea pornită; o pagină în altă limbă face câteva în
plus, pentru traducerile pe care le arată.

### Opțiunile ACF și ACFML

ACFML salvează valorile unei pagini de opțiuni ACF pe limbi (`options_en_*`); o limbă fără valori
proprii arată câmpurile goale cu WPML. Setarea DeVorbaWP **Completează câmpurile de opțiuni goale
din limba implicită** (`acf_options_fallback`, pornită implicit) arată în schimb valoarea din limba
implicită. Când site-ul folosea ACFML (pluginul e instalat, există o opțiune a ACFML însuși sau o
valoare de opțiune a altei limbi e salvată ca o copie a unui câmp din limba implicită, cu aceeași
cheie de câmp; un câmp numit doar ca `en_title` nu contează), importul oprește această setare, ca paginile să arate ca la WPML, iar rularea de probă și
raportul spun asta. Pornește-o în **DeVorbaWP → Setări → Avansat** ca să vezi valorile din limba
implicită în limbile care nu au.

Versiunile mai noi de ACFML (de exemplu 5.4) completează totuși un fel de câmp: un câmp text, zonă
de text sau editor setat pe Tradu, care n-a fost salvat niciodată într-o limbă, arată valoarea din
limba implicită. Când ACFML-ul site-ului are această regulă (importul îi citește fișierele),
importul o păstrează (`acf_options_fallback_text`, setată doar de import), iar rularea de probă și
raportul spun asta. Un câmp salvat gol rămâne gol, la fel și celelalte tipuri de câmpuri.

ACFML salvează și citește, de asemenea, fiecare câmp de opțiuni pe limbi, oricare ar fi preferința
lui de traducere: un câmp setat pe Copiază (`wpml_cf_preferences` 1, des într-un grup de câmpuri
`acf-json` al temei) e doar copiat când salvezi pagina de opțiuni, iar apoi fiecare limbă își citește
valorile ei `options_{lang}_*`. Altfel, DeVorbaWP folosește în comun câmpurile de opțiuni setate pe
Copiază sau Nu traduce (toate limbile citesc `options`). De aceea, pe un site care folosea ACFML,
importul pornește și **Pagini de opțiuni ACF: fiecare limbă are valorile ei (ca la ACFML)**
(`acf_options_per_language`): fiecare limbă își citește și își salvează valorile ei, în
`get_field()`, în buclele `have_rows()` și în pagina de opțiuni din admin, iar o limbă fără valori
arată câmpurile goale, ca la WPML (de exemplu, un email de contact în engleză `help-en@example.org`,
diferit de cel din limba implicită `help@example.org`, rămâne în engleză, iar rusa, nesalvată
niciodată cu ACFML, rămâne goală). Modurile câmpurilor își păstrează sensul pentru articole. Oprește
setarea ca să folosești din nou în comun câmpurile setate pe Copiază.

### Limba site-ului

WPML arăta ecranul de autentificare și adminul în localizarea limbii implicite chiar dacă limba
site-ului WordPress (`WPLANG`) era goală. După migrare WordPress citește `WPLANG`, deci cu ea
goală totul trecea în engleză. Când `WPLANG` e goală, importul o setează la localizarea limbii
implicite (de exemplu `ro_RO`) și raportul spune asta; o limbă deja setată se păstrează, iar
engleza rămâne goală. Când pachetul de limbă WordPress al acelei localizări nu e instalat,
raportul spune și asta: WordPress arată engleza până îl instalezi, iar următoarea salvare din
**Setări → General** (din orice motiv) golește din nou limba site-ului, pentru că acel ecran listează
doar limbile instalate. Instalează pachetul (Panou → Actualizări sau
`wp language core install ro_RO`). Ecranele DeVorbaWP urmează imediat limba site-ului (traducerile lor
vin cu pluginul). Anularea importului pune la loc limba site-ului de dinainte.

### Texte afișate de WPML pe care versiunile anterioare le omiteau

Din 0.9.2 se importă trei feluri de texte WPML; raportul le numără pe fiecare pe linia „Texte”:

- **Textele grupurilor de câmpuri ACF** (ACFML). WPML ține etichetele, instrucțiunile,
  placeholder-ele, opțiunile, etichetele de buton și de layout traduse ale grupurilor de câmpuri ACF
  în pachete „ACF Field Group”. Ele se importă în domeniul `acf-field-group-{id}` (le poți edita în
  **DeVorbaWP → Texte**) și apar traduse pe site: `get_field_object()`, `acf_get_field()` și
  eticheta valorii unui select (o opțiune „Activ” apare „Active” în engleză). Adminul, inclusiv
  editorul grupului de câmpuri, păstrează originalele. Un text schimbat în grupul de câmpuri după
  traducere arată noul original, ca în WPML. Celelalte pachete (Gutenberg, page builder-e) tot nu se
  importă.
- **Textele contextului `WordPress`.** WPML ține textele gettext ale domeniului implicit
  (`_e( 'Statut' )` într-o temă, fără domeniu) în contextul `WordPress`, lângă slug-urile traduse.
  Ele se importă în domeniul `default`, deci site-ul le arată traducerea ca înainte. Slug-urile
  (citite de pasul de setări al importului) și etichetele taxonomiilor din acest context rămân pe
  dinafară.
- **Traducerile care trebuie actualizate.** Când originalul unui text se schimbă, WPML îi marchează
  traducerile „needs update” și le arată în continuare (textul din subsolul unei teme, de exemplu).
  Ele se importă ca traduse: verifică-le în **DeVorbaWP → Texte** când originalul s-a schimbat.
- **Traducerile în chiar limba textului** (din 0.9.6) nu se importă: WPML nu le afișează niciodată, dar
  tabelele lui pot ține așa ceva (un text românesc cu o traducere „în română” scrisă în engleză).
  Raportul le numără la `own_language`. Versiunile mai vechi le importau, iar site-ul le arăta în locul
  originalului: pe un site migrat înainte, golește o astfel de traducere în **DeVorbaWP → Texte**.

### Traduceri care nu sunt afișate

Textele temelor și ale pluginurilor au adesea marcaje: în `%s complete`, codul pune un nume în locul
lui `%s`. Când o traducere cere mai multe valori decât dă originalul (`%s: %s finalizat`) sau are un
marcaj nevalid (un `%` singur), PHP 8 oprește pagina cu o eroare (500). Din 0.9.3, DeVorbaWP importă
o astfel de traducere neschimbată, dar nu o afișează: pagina arată textul original.

- Simularea și raportul le listează (domeniu, original, limbă; cel mult 50, cu totalul).
- `wp devorba strings unsafe` le listează pe toate, oricând; codul de ieșire e 1 când există vreuna.
- Corectează-le în **DeVorbaWP → Texte**, filtrul **Neafișate**: când marcajele se potrivesc cu
  originalul, traducerea apare pe site.
- Raportul numără și traducerile care lasă pe dinafară un marcaj. Ele sunt afișate și nu strică
  nimic, dar poate lipsi un nume sau un număr (`wp devorba strings unsafe --fewer`).

Un site migrat cu o versiune mai veche nu are nevoie de un import nou: actualizează pluginul, apoi
rulează comanda.

**Recitește textele.** WPML poate păstra traduceri pe care nu le afișa (făcute demult, automat sau
pentru un text al unui plugin neînregistrat la el). DeVorbaWP afișează orice traducere completă, deci
unele texte ale site-ului se pot schimba după migrare: parcurge **DeVorbaWP → Texte**, filtrul
**Tradus**, pentru tema și pluginurile pe care le văd vizitatorii.

### Textele pluginurilor și temelor care lipsesc

În timp, WPML adună textele unor pluginuri și teme șterse demult (un plugin vechi de securitate, o
temă încercată o dată). Importul omite textele al căror domeniu de text nu se potrivește cu niciun
plugin sau temă instalată pe site (activă sau nu, inclusiv pluginurile must-use): motivul
`missing_domain`. Rularea de probă și raportul listează fiecare domeniu omis, cu numărul lui.

Un domeniu folosit de codul temei active (și al temei părinte) sau al unui plugin activ (inclusiv
cele active în rețea și must-use) contează ca instalat, chiar dacă nu se potrivește cu niciun
folder sau antet Text Domain: temele apelează des `__( 'Text', 'tema_mea_veche' )` cu un domeniu
al lor. Importul caută domeniul scris literal în apelurile funcțiilor de traducere WordPress
(`__()`, `_e()`, `_x()`, `_ex()`, `_n()`, `_nx()`, `_n_noop()`, `_nx_noop()`, `esc_html__()`,
`esc_html_e()`, `esc_html_x()`, `esc_attr__()`, `esc_attr_e()`, `esc_attr_x()`, `translate()`);
folderele `vendor` și `node_modules` și fișierele PHP de peste 1 MB nu sunt citite. Un domeniu
construit la rulare (o variabilă sau o constantă) nu e văzut: verifică lista, ca mai jos.

Pot fi omise doar domeniile de tip slug (litere mici, cifre, `_` și `-`). Contextele custom ale
API-ului de texte WPML, de exemplu `Theme Options` sau `Footer`, se importă mereu: codul de pe
site le poate citi în continuare.

**Verifică lista.** Codul propriu al site-ului poate folosi un domeniu de tip slug care nu se
potrivește cu niciun plugin sau temă instalată (de exemplu domeniul unui framework de temă sau al
unui cod pus în `functions.php`). Textele lui sunt omise și ele. Dacă un domeniu din listă e încă
folosit, rulează din nou importul cu toate textele, înainte să ștergi datele WPML (după aceea nu
mai există):

```
wp devorba import-wpml --reset --all-string-domains
```

`--reset` e necesar odată ce site-ul e migrat; înlocuiește din nou legăturile de traducere și
textele DeVorbaWP cu datele WPML, așa că traducerile textelor editate în DeVorbaWP de la migrare
se pierd. `wp devorba cleanup-wpml` și ecranul din admin te avertizează cu
numărul textelor omise înainte să șteargă datele WPML.

### Pluginuri SEO

**Yoast SEO și Rank Math** au suport (din 0.9.7): sitemap-ul lor de la rădăcină listează toate limbile
care nu sunt ascunse, iar titlurile, descrierile și etichetele de breadcrumbs se traduc în
**DeVorbaWP → Texte**.

All in One SEO și SEOPress au o integrare WPML: sub WPML, se puteau baza pe
el pentru limbile site-ului (sitemap-uri pe limbi, titluri și descrieri, limba datelor proprii).
Fără WPML, integrarea rămâne oprită (DeVorbaWP nu se dă drept WPML, vezi secțiunea 6), așa că
sitemap-ul lor poate lista doar o parte din adresele celorlalte limbi, poate lista în continuare
adresele limbilor ascunse (doar sitemap-ul WordPress le lasă pe dinafară), iar setările pe limbi
ale pluginului SEO pot să nu se mai aplice. Verificările de dinainte de import și raportul le numesc pe cele active
(un avertisment, nu blochează importul).

Ce poți face:

- după import, compară sitemap-ul lor cu lista de la `capture-urls` și cu sitemap-ul WordPress
  (`/wp-sitemap.xml`);
- ca să listezi toate limbile publice, oprește sitemap-ul pluginului SEO și trimite motoarelor de
  căutare sitemap-ul WordPress: DeVorbaWP îl umple cu toate limbile care nu sunt ascunse;
- verifică titlurile și descrierile câtorva pagini traduse.

**Linkurile hreflang.** Cu Yoast SEO sau Rank Math, add-on-ul WPML SEO mută linkurile hreflang din pagini
în sitemap, iar fără WPML sitemap-ul nu le mai are. Din 0.9.6, importul pornește în acest caz linkurile
hreflang ale DeVorbaWP, în pagini, și raportul o spune. Pe un site migrat cu o versiune mai veche,
verifică **Setări → Avansat**, „Anunță motoarele de căutare despre traduceri (hreflang)”.

Cu Yoast SEO, adresa canonică, `og:url`, datele structurate și breadcrumbs-urile unei pagini traduse
sunt ale paginii înseși, chiar dacă tabelul Yoast ține altă adresă: DeVorbaWP le corectează la
afișare (din 0.9.5), cum făcea add-on-ul WPML SEO. Căutările Yoast
după adresă (ruta lui REST `get_head`) citesc în continuare tabelul: ca să-l corectezi și pe el,
rulează `wp yoast index --reindex`.

### Adresele cu litere chirilice

Importul păstrează toate adresele așa cum sunt, și pe cele chirilice. Conținutul nou în rusă primește litere
latine (`/ru/prodaja-doma/`; **Setări → Avansat**). Ca să convertești adresele existente, după ce ai verificat
migrarea, fă un backup și rulează:

```bash
wp devorba latin-slugs --dry-run
wp devorba latin-slugs
```

Adresele vechi redirecționează (301) spre cele noi. Motoarele de căutare le înlocuiesc în câteva săptămâni:
fă conversia o singură dată. Golește apoi cache-ul de pagini.

### Probleme: paginile traduse răspund cu 404 (colaționarea bazei de date)

Pe un site vechi, tabelele WordPress pot folosi altă colaționare decât cea pe care WordPress o
folosește azi pentru tabele noi (de exemplu `utf8mb4_unicode_ci`, în timp ce tabelele noi primesc
`utf8mb4_unicode_520_ci`). Înainte de 0.8.2, DeVorbaWP își crea tabelele cu cea nouă, iar MySQL
refuză să compare două colaționări ale aceluiași set de caractere: fiecare interogare de limbă
eșua cu `Illegal mix of collations ... for operation '='`, nu se găsea nimic, iar articolele,
paginile și termenii traduși răspundeau cu 404 (pe majoritatea paginilor, și în limba implicită).

De la 0.8.2, DeVorbaWP își creează tabelele în colaționarea lui `wp_posts`. După actualizare,
tabelul existent al traducerilor (singurul tabel DeVorbaWP unit cu tabelele WordPress) e convertit
o dată la acea colaționare: de primul ecran de admin, de **orice comandă WP-CLI** (chiar și
`wp option get home`) sau de WP-Cron, pe care actualizarea îl programează când a rulat într-o
cerere a unui vizitator. O cerere a unui vizitator îl convertește ea însăși doar când interogările
de limbă chiar eșuează acolo (ca un site al cărui cron nu rulează să nu rămână stricat). Conversia
rulează sub un lock, așa că două cereri nu convertesc niciodată în același timp. Și importul îl convertește când pornește, după
confirmare (simularea o arată ca avertisment). Dacă conversia nu rezolvă problema, de exemplu
pentru că `wp_posts` și `wp_term_taxonomy` au chiar ele colaționări diferite sau pentru că
utilizatorul bazei de date nu are voie să facă `ALTER`, importul e blocat, iar o notificare în
admin arată eroarea bazei de date; notificarea are și un buton care convertește tabelul. Când
tabelele WordPress diferă între ele, convertește-le la o singură colaționare (cere ajutorul
furnizorului de găzduire), apoi rulează importul.

Ca să vezi colaționările sau să convertești din WP-CLI:

```
wp devorba collation
wp devorba collation --fix
```

După conversie, **golește cache-ul paginilor** (pluginul de cache, cache-ul serverului sau al
CDN-ului): paginile puse în cache cât timp interogările eșuau sunt tot cele cu 404.

## 6. Teme și pluginuri care folosesc cod WPML

DeVorbaWP are un strat de compatibilitate WPML, pornit implicit pe site-urile migrate: oferă
constantele `ICL_LANGUAGE_CODE` și `ICL_LANGUAGE_NAME`, funcțiile `icl_get_languages()`,
`icl_object_id()`, `icl_t()`, `icl_register_string()` și `icl_translate()`, filtrele și acțiunile
publice WPML pentru limbi, ID-uri traduse și texte (`wpml_current_language`, `wpml_object_id`,
`wpml_translate_single_string`...) și markup-ul vechi al selectorului din
`do_action( 'wpml_add_language_selector' )`, cu clasele CSS ale WPML. Îl poți opri din
**DeVorbaWP → Setări → Avansat** (Compatibilitate cu WPML) sau cu
`define( 'DEVORBA_WPML_COMPAT', false );`. Cum arată acel selector (aspect, nume, drapele) setezi
în **DeVorbaWP → Setări → Selector de limbă**, cu previzualizare.

Intenționat, **nu** definește `ICL_SITEPRESS_VERSION`, clasa `SitePress` sau variabila globală
`$sitepress`. Pluginurile terțe (Yoast SEO, ACF, Contact Form 7...) caută aceste nume ca să-și
pornească propria integrare WPML, care apoi apelează funcții interne WPML ce nu există: cu
DeVorbaWP, aceste integrări rămân oprite, intenționat.

O temă care testează aceste nume va lua alt drum în cod după migrare sau va da eroare la apeluri
de tipul `$sitepress->...`. Cazul obișnuit e `if ( defined( 'ICL_SITEPRESS_VERSION' ) )` în jurul
unui selector de limbă sau al unor apeluri `icl_object_id()`: după migrare blocul nu mai rulează și
trebuie schimbat de mână în `defined( 'ICL_LANGUAGE_CODE' )`. Verificările scanează fișierele PHP ale temei active și ale temei
părinte (fără `vendor` și `node_modules`) și listează fiecare loc, cu fișier și linie, ca
avertisment (nu blochează importul). Înlocuiește aceste teste cu:

```php
if ( defined( 'ICL_LANGUAGE_CODE' ) ) { ... }
```

iar apelurile pe `$sitepress` cu API-ul public, de exemplu
`apply_filters( 'wpml_current_language', null )`.

Încă două comportamente WPML pe care se bazează codul temelor:

- **Meniuri cerute după nume.** `wp_nav_menu( array( 'menu' => 'Main menu' ) )` (după ID, slug,
  nume sau obiect) arată traducerea meniului în limba curentă, ca sub WPML.
- **Slug-urile termenilor din limba implicită.** Sub WPML, codul temelor cere des un termen după
  slug-ul lui din limba implicită (`new WP_Query( array( 'category_name' => 'stiri' ) )`, un
  `tax_query` după slug, `get_term_by( 'slug', ... )`, `get_terms( array( 'slug' => ... ) )`) și
  primește totuși termenul din limba curentă. Pe un site migrat, cu stratul de compatibilitate
  pornit, DeVorbaWP face la fel: slug-ul e înlocuit cu slug-ul traducerii lui în limba curentă.
  Interogarea principală a paginii rămâne neatinsă (`/en/category/stiri/` rămâne 404, deci fără
  URL-uri duplicate). Merge doar pe site-urile migrate (`devorba_migrated_at`); filtrul
  `devorba/compat/term_slugs` îl pornește sau îl oprește în rest. Filtrul e citit când se încarcă
  pluginurile, înaintea temei: pune-l într-un plugin sau într-un mu-plugin, nu în `functions.php`
  al temei:

  ```php
  add_filter( 'devorba/compat/term_slugs', '__return_true' );
  ```
- **Datele într-o limbă comutată.** O temă care afișează o parte din pagină în altă limbă cu
  `do_action( 'wpml_switch_language', 'en' )` (și revine cu limba paginii sau cu `null`) primește
  datele (`get_the_date()`, `the_date()`, `date_i18n()`, `wp_date()`) și textele WordPress în acea
  limbă, ca sub WPML: comutarea schimbă și localizarea WordPress, iar revenirea o restabilește.
  Pachetul de limbă al acelei localizări trebuie să fie instalat (Panou → Actualizări, sau
  `wp language core install en_GB`), altfel WordPress afișează engleza. Fiecare comutare la altă
  localizare reîncarcă fișierele de traducere încărcate (și, cu texte traduse ale grupurilor de
  câmpuri ACF, câmpurile ACF încărcate), ca sub WPML: comută o dată în jurul unui bloc întreg, nu
  la fiecare articol dintr-o buclă lungă.
- **`wpml_permalink`.** `apply_filters( 'wpml_permalink', $url, 'en' )` cu URL-ul unui articol sau
  termen care are o traducere publicată în engleză dă URL-ul acelei traduceri, ca sub WPML,
  păstrând ce urmează după element în URL (`page/2/`, `feed/`, `comment-page-2/`); orice alt URL
  primește doar prefixul limbii.

## 7. Ce nu se migrează

- Job-urile de traducere WPML, editorul de traduceri (ATE), rolurile de traducător și memoria de
  traduceri. DeVorbaWP nu are nimic din acestea.
- Pachetele de texte: blocuri Gutenberg, page buildere și pachetele altor pluginuri, precum și
  textele din contextul `WordPress`, în afară de slug-uri. Textul tradus al unui articol e de
  regulă salvat chiar în articolul tradus, așa că paginile își păstrează conținutul; ce citește un
  plugin doar din pachetul lui nu se preia.
- Textele fără o traducere finalizată.
- Etichetele grupurilor de câmpuri ACF (textele `acf-field-group-*`).
- Legăturile de traducere care nu sunt articole sau termeni (comentarii, pachete).
- Selectoarele WPML din afara meniurilor (zone de widgeturi, footer-ul, linkurile spre traducerile
  articolului, widgeturile de limbă WPML, shortcode-uri în articole, blocurile de selector WPML):
  raportul le listează; pune
  acolo selectorul DeVorbaWP (`[devorba_switcher]`, blocul sau funcția). Selectoarele din meniuri
  se convertesc (vezi secțiunea 4).
- Setările add-on-urilor (Media Translation, WooCommerce Multilingual, opțiunile ACFML în afară
  de preferințele câmpurilor...).
- Ce primeau pluginurile SEO de la WPML (vezi „Pluginuri SEO” în secțiunea 5).
- Textele pluginurilor și temelor care nu sunt instalate, dacă nu imporți cu
  `--all-string-domains`.
- Datele proprii WooCommerce Multilingual: prețurile pe valute (mai multe valute nu sunt
  suportate), setările lui și limba comenzilor existente (folosesc limba implicită). Produsele,
  variațiile, categoriile, etichetele și atributele de produs se importă; vezi
  [WooCommerce](#woocommerce).
- ID-urile de structură LearnDash (`course_id`, `lesson_id`, `ld_course_steps`, `quiz_pro_id`,
  `ld_quiz_questions`...) nu se mapează între limbi, exact ca în WPML: fiecare curs tradus e un
  curs separat, cu structura lui.
- „Display as translated” (afișarea originalului când lipsește traducerea) și redirecționarea
  după limba browserului nu sunt suportate.

Analiza listează, cu numere, pachetele de texte, job-urile de traducere, textele netraduse și
celelalte legături care nu vor fi importate.

## 8. Revenirea la WPML

Cât timp nu ai șters datele WPML, revenirea înseamnă: dezactivezi DeVorbaWP, apoi activezi din
nou WPML și add-on-urile lui. WPML își găsește datele exact cum le-a lăsat.

Ce se pierde: tot ce trăiește doar în DeVorbaWP și s-a făcut după import, de exemplu legăturile de
traducere create sau schimbate, traducerile textelor și setările DeVorbaWP. WPML nu cunoaște limba
articolelor sau termenilor creați după import. Articolele și termenii înșiși sunt conținut
WordPress obișnuit: modificările făcute în ei rămân.

După ce datele WPML au fost șterse, singura cale înapoi e backup-ul.

## 9. Ștergerea datelor WPML (după aproximativ 30 de zile)

DeVorbaWP nu mai are nevoie de datele WPML, dar ele sunt calea ta înapoi. Așteaptă până ești
sigur că totul funcționează; recomandăm cel puțin 30 de zile (ecranul din admin arată câte zile au
trecut de la migrare, dar nu impune limita). Fă întâi un backup proaspăt. **Operațiunea e
ireversibilă.**

Ștergerea e refuzată pe un multisite, cât timp site-ul nu e migrat, cât timp un import e în desfășurare și cât timp
un plugin sau add-on WPML e activ (foldere care încep cu `sitepress-` sau `wpml-`, `acfml`,
`woocommerce-multilingual`, `ld-multilingual`, `wp-seo-multilingual`,
`gravityforms-multilingual`, `contact-form-7-multilingual`, `buddypress-multilingual`).

Se șterg exact următoarele (ambele uși de intrare listează fiecare element, cu numere, înainte
să te întrebe ceva):

- tabelele bazei de date al căror nume începe cu `{prefix}icl_` (doar prefixul acestui site),
  cu rândurile lor;
- opțiunile al căror nume începe cu `icl_`, `_icl_`, `_wpml_`, `wpml_`, `wpml-`, `wpml.` sau
  `wpml(` (cu litere mari sau mici, deci și `WPML(TM)`...), precum și transient-urile și
  transient-urile de site, cu timeout-urile lor, al căror nume începe cu `wpml_`, `wpml-`,
  `wpml.` sau `wpml(`;
- ierarhiile de termeni păstrate de WPML pe limbi: opțiunile numite `{taxonomie}_children_{limbă}`,
  `{taxonomie}_children_all` și `{taxonomie}_children_` (`{taxonomie}_children`, a WordPress, rămâne);
- meta-urile de articole `_wpml_*`, `_icl_*` și `wpml_media_processed`;
- meta-urile de termeni `_wpml_*` și `_icl_*`;
- meta-urile de utilizatori `icl_*`, `wpml_*`, `_wpml_*`, `wpml-*` și `{prefix}wpml_*`.

Nimic altceva: datele DeVorbaWP, conținutul tău, copiile de widgeturi `widget_*_icl` (inclusiv
`widget_icl_lang_sel_widget`), numele care doar conțin „wpml” (`rank_math_wpml_*`...) și setările
câmpurilor ACF (din care stratul de compatibilitate citește încă preferința ACFML) rămân.

În admin: în ecranul de import (**DeVorbaWP → Prezentare**, **Vezi raportul**), secțiunea
**Șterge datele WPML**, apasă **Arată ce
se va șterge**, citește lista, bifează „Am făcut un backup complet al bazei de date și al
fișierelor și înțeleg că operațiunea e ireversibilă”, scrie `ȘTERGE` (se acceptă și `ŞTERGE` și
`STERGE`, cu majuscule) și apasă **Șterge datele WPML**.

Din WP-CLI:

```
wp devorba cleanup-wpml --dry-run
wp devorba cleanup-wpml
```

`--dry-run` doar listează ce s-ar șterge. Fără ea, comanda listează tot, îți cere să confirmi
backup-ul, apoi să scrii `ȘTERGE`. `--yes` sare peste ambele întrebări. Coduri de ieșire:

- `0`: datele au fost șterse; cu `--dry-run`: există date de șters și nimic nu blochează;
- `1`: refuzată, eșuată sau nu mai există date WPML de șters. Asta e valabil și pentru
  `--dry-run`: o rulare de probă pe un site unde totul a fost deja șters iese cu `1`.

Când ultimul import a omis textele unor pluginuri și teme care lipsesc, ambele uși de intrare te
avertizează întâi cu numărul lor: traducerile lor se duc odată cu datele WPML (vezi „Textele
pluginurilor și temelor care lipsesc” în secțiunea 5).

Fiecare element șters e înregistrat (opțiunea `devorba_wpml_cleanup`), așa că o rulare care se
oprește la jumătate lasă o evidență completă; rulează din nou ca să ștergi ce a rămas.
