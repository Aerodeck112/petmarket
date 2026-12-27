# Jurnal de modificări

## 0.1.12 — 27.12.2026 (actualizare: produsele Pamas care lipseau + prețurile Pamas aplicate automat)

Înlocuiește pachetul 0.1.11 (prea mare pentru încărcarea din admin); 0.1.11 nu trebuie instalat.

- La instalare se adaugă și se publică direct, „în stoc”, **376 de produse** din oferta Pamas Trading din 10.12.2026 care nu existau pe site (lot `pamas-2026-12`):
  - prețul = prețul de listă cu TVA × 1,15, rotunjit în jos la ban (identic cu prețul-țintă din fișierul proprietarului), cu cota de TVA din listă (11% hrană și suplimente, 21% accesorii și cosmetice);
  - cod Pamas, EAN, brand și categorie; descriere din feedul Pamas pentru cele 238 găsite acolo cu cod și EAN identice;
  - pozele (239 de produse) se afișează imediat de la adresa din feedul Pamas; cronul le copiază apoi pe server, optimizate WebP, câte 30 pe minut (gata în aproximativ 15 minute); pozele care nu mai există la furnizor se scot din fișă;
  - 137 de produse nu au poză în feed (mai ales hăinuțele, culcușurile și sisalurile Mon Petit Ami): apar cu „Fotografia vine curând” până se adaugă poza;
  - cele 96 de poziții blocate de proprietar (medicamente, antiparazitare, biocide, EAN invalid, Dashi cu EAN comun) **nu** se adaugă.
- **Prețurile Pamas se aplică automat** la instalare (fără „Verifică” / „Aplică”): potrivirile exacte cod + EAN primesc prețul de listă + 15%, iar produsele hrană cu cota implicită a magazinului (21%) primesc cota din listă (11%). Diferențele de peste 30%, produsele cu regim special și potrivirile incerte rămân neatinse (lista lor e în pagina Liste prețuri furnizori). Anulare: Catalog → Gestiune prețuri → Istoric.
- Importul pe loturi nu mai creează un produs dacă pe site există deja unul cu același EAN și salvează EAN-ul produselor noi.

## 0.1.10 — 27.12.2026 (actualizare: conectorul VITIM AI)

- Conectorul panoului VITIM AI (`app/Support/Vitim.php`) este legat de aplicație și **stă oprit până se pune codul de conectare** (`VITIM_CONNECTION_CODE`) în `.env` pe server.
  - semnal orar către panou, doar cu date tehnice: versiunile (PHP, Laravel, conector), spațiul liber pe disc și adresa site-ului;
  - remedieri SEO pornite din panou, dintr-o listă fixă (titlu, descriere, canonical, Open Graph, limbă, viewport, text alternativ, date structurate, llms.txt), prin cereri semnate, valabile 5 minute și acceptate o singură dată; se completează doar ce lipsește;
  - nu atinge administrarea, paginile clienților autentificați, coșul, finalizarea comenzii, confirmarea comenzii, contul de client și dezabonarea de la newsletter;
  - nu trimite date despre comenzi sau clienți; asistentul de chat și formularele nu sunt conectate;
  - `VITIM_REMOTE_FIXES=false` oprește remedierile de la distanță.
- Include tot din 0.1.9 (prețurile din lista furnizorului Pamas).

## 0.1.9 — 26.12.2026 (actualizare: prețuri din lista furnizorului Pamas)

- Pagină nouă **Catalog → Liste prețuri furnizori**: prețurile produselor existente se actualizează din lista furnizorului, după regula „preț de listă cu TVA + adaos de cel mult 15%”, rotunjit în jos la ban.
  - lista Pamas Trading din 10.12.2026 (1.328 de poziții) vine cu actualizarea; o listă nouă se încarcă direct, în format Excel (.xlsx), .csv sau .json;
  - potrivirea e exactă: codul furnizorului = SKU-ul produsului **și** EAN-ul = EAN-ul produsului; potrivirile incerte (doar cod sau doar EAN, coduri care arată produse diferite, dubluri, regim special, TVA diferit, diferențe de peste 30%) rămân la verificare și nu se aplică;
  - previzualizare pe fiecare produs și raport CSV descărcabil, înainte de orice scriere;
  - se schimbă doar prețul normal (și, la cerere, cota de TVA a produselor care au cota implicită a magazinului); descrierile, pozele, codurile, categoriile, stocul, publicarea și promoțiile rămân neatinse;
  - un produs al cărui preț s-a schimbat după previzualizare este sărit; reluarea aceleiași liste nu mai schimbă nimic;
  - modificarea apare în Catalog → Gestiune prețuri și se poate anula de acolo (inclusiv TVA-ul).
- Comanda `php artisan petmarket:supplier-prices` face același lucru din linia de comandă.
- Cheie nouă de semnare pentru pachetele de actualizare.

## 0.1.8 — 16.12.2026 (actualizare: Dona VET activ pe site, fără „stoc epuizat”)

- Toate produsele Dona VET (76) devin **active pe site și în stoc** la aplicarea actualizării. Dacă lotul nu fusese importat, se importă automat. Cele 3 VetAria+ care existau deja pe site rămân neschimbate.
- Niciun produs nu mai rămâne „Stoc epuizat”: produsele epuizate trec „În stoc”. Cele care nu se mai găsesc la furnizor se șterg manual din Produse.
- Catalog → Loturi furnizori: la „Importă” se poate bifa „Publică direct pe site și pune în stoc”; produsele deja publicate apar în raport ca „publicat”, nu ca un conflict.

## 0.1.7 — 15.12.2026 (actualizare: lot Dona VET + aparatura întâi)

- **Aparatura pentru clinici apare prima** în Echipamente veterinare: în ordinea „Recomandate”, produsele din ATI/anestezie, cabinete-clinici, chirurgie, cuști de internare, iluminare, mobilier inox, oxigenoterapie și stomatologie vin înaintea consumabilelor, instrumentarului și materialelor de sutură, de la cele mai valoroase. Fiecare categorie are acum câmpul „Prioritate în listări” (Catalog → Categorii), ca ordinea să poată fi reglată din admin. Celelalte sortări (preț, cele mai noi etc.) rămân neschimbate.
- Pagină nouă **Catalog → Loturi furnizori**, cu primul lot: **Dona VET** (79 de produse ICF, DRN – Solo, Derma/Epato/Direne/Enterofilus WD – și VetAria+):
  - „Verifică” arată raportul pe fiecare SKU fără să scrie nimic: nou, de actualizat, conflict (produs deja existent pe site) sau eroare;
  - „Importă ca ciorne” creează produsele ca ciorne, cu „stoc epuizat”, nevizibile pe site, în ordinea de publicare recomandată; prețul este cel final, cu TVA (11% sau 21% pe produs); imaginile se copiază în uploads/products/donavet; descrierile sunt curățate și au titluri pe secțiuni;
  - importul se poate relua oricând, fără dubluri; produsele existente deja pe site (cele 3 VetAria+) și cele publicate deja nu se modifică;
  - „Anulează lotul” șterge ciornele lotului; produsele deja publicate rămân.
  - Același lucru din linia de comandă: `php artisan petmarket:import-batch donavet-2026-12 --dry-run` / fără opțiuni / `--rollback`.
- Produse: filtru nou „Lot import furnizor” și acțiunea în bloc „Publică și pune în stoc”, după verificarea prețurilor, textelor, imaginilor și stocului.

## 0.1.6 — 08.12.2026 (actualizare: gestiune prețuri)

- Pagină nouă **Catalog → Gestiune prețuri**: modificări de preț în bloc pe tot catalogul, pe categorii (cu subcategoriile lor) și/sau pe branduri.
  - scumpire sau ieftinire cu un procent sau cu o sumă fixă, opțional și pentru prețurile reduse existente;
  - promoții cu reducere procentuală sau cu sumă fixă, cu dată de început și de sfârșit (după dată, prețul revine singur la normal);
  - încheierea promoțiilor dintr-un clic;
  - rotunjire opțională: la leu, cu terminația ,99 sau ,90;
  - previzualizare (câte prețuri se schimbă, exemple „acum / după”) înainte de aplicare;
  - istoric cu „Anulează”: prețurile revin la cele de dinainte; produsele modificate între timp rămân neatinse.
- Prețurile din **Echipamente veterinare** (toate subcategoriile) cresc cu 10%, o singură dată, la aplicarea actualizării. Modificarea apare în istoric și se poate anula de acolo.
- Fiecare modificare de preț intră în istoricul de prețuri, deci prețul tăiat la promoții respectă în continuare regula celor 30 de zile (Omnibus).

## 0.1.5 — 07.12.2026 (actualizare: PETPRO+ doar pe rețetă)

- Toate produsele PETPRO+ (Hepatic 30 și 90 capsule) sunt marcate „Medicament cu rețetă veterinară”: rămân vizibile pe site, cu preț, dar nu se mai pot pune în coș; în locul butonului apar explicația și datele de contact.
- Orice produs PETPRO+ adăugat de acum înainte (din admin sau la import) primește automat aceeași restricție; se poate schimba din fișa produsului.

## 0.1.4 — 30.11.2026 (actualizare: fără „by HiKeVet”)

- Magazinul nu mai apare ca „by HiKeVet”: eticheta de lângă logo, titlurile pentru Google, descrierile, subsolul, emailurile și instalatorul folosesc doar „Pet Market”.
- Emailurile către clienți au în antet logo-ul Pet Market (în locul logo-ului clinicii).
- Prima pagină, pagina de produs și newsletterul nu mai fac trimitere la clinica HiKeVet sau la medicii ei („Ales cu grijă”, „Nu știi ce să alegi? Sună-ne”, „Sfaturi pentru animalul tău”).
- La actualizare, textele deja salvate (setări, bannere, pagini, articole) se curăță automat de mențiunile „by HiKeVet”.

## 0.1.3 — 28.11.2026 (actualizare: telefonul la comandă)

- La finalizarea comenzii, numărul de telefon scris cu spații, cratime sau paranteze („0722 145 678”, „+40 (722) 145-678”) era respins ca invalid; acum se acceptă și se salvează fără separatori.
- Pagina de import a catalogului descrie corect sursa datelor (exportul CSV și pachetele de imagini).

## 0.1.2 — 28.11.2026 (actualizare: SEO, accesibilitate, conformitate legală)

### Legal (România)
- Documente legale noi, versionate: Termeni și condiții, Politica de retur (rambursare în 14 zile, excepțiile din art. 16 OUG 34/2014), Formular de retragere (anexa 1 OUG 34/2014), Livrare, Politica de confidențialitate (GDPR complet, ANSPDCP) și Politica de cookies (lista cookie-urilor). Paginile editate deja din admin cu o versiune nu se suprascriu.
- Butonul final din coș: „Comandă cu obligație de plată” (OUG 34/2014, art. 8).
- Prețul pe unitatea de măsură (lei/kg, lei/l) la hrană, diete, nisip, igienă și suplimente; cantitatea netă se poate corecta din fișa produsului.
- Prețul tăiat la reduceri este cel mai mic preț din ultimele 30 de zile (Omnibus), iar procentul se calculează față de el.
- Tabul „Producător și siguranță” pe pagina produsului (GPSR, Regulamentul UE 2023/988): producător (din fișa brandului), distribuitor, identificare, avertismente.
- Subsolul: datele complete ale firmei (sediu, Reg. Com., CUI, capital social dacă e completat), „Formular de retragere”, „Setări cookie-uri” (retragerea acordului oricând); s-a scos linkul către platforma europeană SOL, desființată din 20.07.2025; rămâne SAL ANPC. Loc pentru logo-ul comun UE de vânzător online de medicamente veterinare (Setări magazin).
- Recenzii: textul despre cum sunt verificate (Omnibus).
- Termenul de livrare afișat vine din Setări magazin (implicit 1–4 zile lucrătoare); s-a scos promisiunea „pleacă în aceeași zi”.

### SEO și accesibilitate
- `www.pet-market.ro` → `pet-market.ro` cu redirect 301 (o singură adresă pentru Google).
- Titluri unice pentru subcategoriile cu nume generic („Uscată – Câini – Suport renal”) și pentru produsele cu același nume; descrieri meta generate din produs/categorie, tăiate la cuvânt întreg; titlurile lungi fără sufixul magazinului.
- Linkurile de paginare au slash final (fără redirecturi interne).
- Contrast AA pentru textele pe magenta, portocaliu, verde și gri; nume accesibile pentru butoanele Cont, Favorite, Coș; ordinea titlurilor h1 > h2 > h3; proporția corectă a logo-ului.

## 0.1.1 — 27.11.2026 (actualizare: produse cu rețetă)

- Medicamentele veterinare cu rețetă (584), produsele de uz exclusiv veterinar (10) și cele vândute doar la sediu (4) nu se mai pot comanda online; motivul apare pe card și pe pagina produsului, cu adresa și telefonul.
- La actualizare, o migrare aplică restricțiile pe produsele deja importate; produsele care au deja o restricție setată din admin rămân neschimbate. Dacă produsele nu sunt încă importate, restricțiile se aplică la import.
- Admin: câmpul și filtrul „Restricție de vânzare”; textele afișate se editează din Setări magazin → Reguli comerciale.
- Include și corecturile din 25–27.11: prima pagină (dale, „Cele mai căutate”, bannere, telefon), încadrări corectate, `.htaccess` pentru instalarea în `public_html`.

## 0.1.0 — 23.11.2026 (prima versiune de probă)

### Magazin
- Catalog cu adresele WooCommerce păstrate: `/produs/…`, `/categorie-produs/…/…/`, `/brand/…`, `/eticheta-produs/…`, `/magazin/`, `/cos/`, `/finalizare/`, `/contul-meu/`.
- Filtre fără reîncărcarea paginii (brand, atribute, preț, stoc, reduceri), sortările WooCommerce, căutare cu sugestii (nume, brand, SKU, EAN).
- Pagina de produs: galerie cu zoom, variante, stoc în timp real, prețul cel mai mic din ultimele 30 de zile la reduceri (Omnibus), specificații, recenzii, produse similare.
- Produsele cu rețetă se afișează cu preț, dar fără coș, cu telefonul magazinului (ca în magazinul vechi).
- Coș lateral, bara „livrare gratuită” cu Hiko, cupoane, finalizare pentru persoane fizice și juridice (CUI, Reg. Com.), cont opțional.
- Reguli preluate: livrare cu curier 23 lei, gratuită de la 1.000 lei, fără TVA pe livrare; ramburs și transfer bancar; TVA 21% implicit, cotă pe produs.
- Cont client: comenzi, „comandă din nou”, adrese, date, favorite. Parolele WordPress vechi sunt acceptate.
- SEO: sitemap index cu imagini, robots.txt, date structurate Product / BreadcrumbList / PetStore, canonical, paginile filtrate cu noindex, feed Google Merchant, redirecturi 301 pentru adresele vechi.
- Cookie-uri de măsurare (GTM, GA4, Google Ads, Meta) doar după accept; evenimente GA4 ecommerce.

- Prețurile afișate sunt prețuri de vânzare; TVA-ul se aplică la factură, în programul de facturare.
- Transfer bancar în contul Libra Internet Bank al FEST4PETS SRL; suport online 09:00 – 16:30.

### Ecolet
- Trimiterea comenzii în „Comenzi de trimis” din Ecolet (adresă, localitate din nomenclatorul Ecolet, greutate, ramburs), manual sau automat.
- AWB-ul, curierul și statusul vin înapoi la 10 minute: comanda trece în „Expediată” (clientul primește emailul cu AWB) și în „Finalizată” la livrare.
- AWB-ul în PDF direct din pagina comenzii; test de conexiune din Setări magazin.

### Instalare directă pe pet-market.ro
- Magazinul vechi rămas în `public_html_vechi` este găsit automat: imaginile se copiază de pe disc, iar prețurile, reducerile, stocul exact și starea produselor se citesc din baza WooCommerce (`wp-config.php`).
- Cheie nouă de semnare a actualizărilor, inclusă în pachet.

### Instalare fără Terminal
- Pentru găzduirile la care domeniul servește fix `public_html`: pachetele se dezarhivează în `public_html`, iar fișierul `deploy/public_html.htaccess` trimite toate adresele în `petmarket/public` (testat pe Apache 2.4 + PHP 8.3, instalare completă).

### Produse care nu se vând online
- Toate produsele scanate după statutul legal: online se vând doar medicamentele veterinare fără rețetă (Legea 160/1998, art. 37; Regulamentul (UE) 2019/6). 598 de produse nu se mai pot pune în coș (pe site-ul vechi erau marcate doar 78): antibiotice, vaccinuri, hormoni, antiinflamatoare, injectabile, medicamente pentru animale de fermă și cai, antiparazitarele cu rețetă (Bravecto, NexGard, Simparica, Credelio, Stronghold, Advocate...).
- Motivul se vede pe site: „Cu rețetă” (se ridică de la sediu, cu rețeta), „Uz veterinar” (anestezice, sedative, eutanasiante) sau „Doar la sediu”; textele se editează din Setări magazin → Reguli comerciale.
- În admin: câmpul „Restricție de vânzare” pe fiecare produs și filtrul cu același nume în lista de produse.

### Instalare fără site-ul vechi
- Exportul CSV din WooCommerce (25.11.2026) e inclus: prețuri, promoții, stoc exact, greutate (pentru Ecolet), EAN, TVA redus (118 produse), produsele care nu se vând online (78) și cele 99 de ciorne.
- Pachet separat cu imaginile produselor, gata optimizate; se leagă automat la import. WordPress și baza lui nu mai sunt necesare.

### Catalog curățat, pe structura veche
- Se păstrează categoriile și adresele de pe pet-market.ro (Hrană, Diete, Suplimente, Accesorii, Igienă, Echipamente veterinare); categoriile veterinare razlețe sunt strânse în „Farmacie veterinară”.
- Dublurile unite, „Fără categorie” eliminat: toate cele 5.724 de produse încadrate (137 de categorii), cu animalul (filtrul „Animal”) și brandul (161 de branduri unificate).
- Redirect 301 pentru adresele categoriilor unite și ale brandurilor dublate; redirecturile răspund și la cererile HEAD.
- Paginarea veche `/categorie-produs/…/page/N/` duce la pagina corespunzătoare.

### Administrare
- Panou cu vânzări azi / 7 / 30 de zile, grafic, comenzi recente, stoc redus.
- Comenzi: tab-uri pe status, filtre, export CSV, pagina comenzii cu schimbare de status (cu restituirea stocului), AWB și link de urmărire, încasare, note interne sau către client, proformă și listă de picking.
- Produse: formular pe tab-uri, variante, galerie, atribute, upsell / cross-sell, editarea stocului direct din listă, reduceri în masă, duplicare, export.
- Categorii, branduri, atribute și filtre, cupoane cu toate restricțiile WooCommerce, clienți, recenzii, metode de livrare, bannere, abonați newsletter, registru de stoc.
- Import catalog din browser, pe loturi, și copierea imaginilor pe server.

### Platformă (preluată din HiKeVet)
- Instalator web pentru cPanel cu cod de acces, actualizări ZIP semnate Ed25519 cu backup și revenire, backup zilnic criptat, roluri și permisiuni, 2FA, jurnal de audit.
- Design: paleta muralului HiKeVet, Hiko (ciobănescul) și Raza (pisica cu ochelari) pe tot site-ul, logo-ul și imaginile din magazinul actual.
