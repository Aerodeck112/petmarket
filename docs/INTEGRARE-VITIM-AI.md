# Conectarea cu panoul VITIM AI — legată în versiunea 0.1.10

Stare: **legat de aplicație în versiunea 0.1.10** (configurare, rută, middleware, semnal orar, test
`tests/Feature/VitimConnectorTest.php`). Stă oprit până se pune `VITIM_CONNECTION_CODE` în `.env` pe server.
`widget()` și `lead()` nu sunt folosite.

Conectorul `app/Support/Vitim.php` (versiunea 2.0.1) leagă platforma, în două sensuri, de panoul VITIM AI
(ai.vitim.ro):

- **site → panou:** semnalul orar (versiuni, spațiu liber: pentru monitorizare), opțional cererile din formulare și
  asistentul de chat;
- **panou → site:** remedieri SEO dintr-o listă fixă (titlu, descriere, canonical, Open Graph, limbă, viewport,
  text alternativ, date structurate, llms.txt). Se completează doar ce lipsește; nimic existent nu se înlocuiește.

Instalarea de referință, cu teste, este în depozitul `Aerodeck112/sevaliamedica` (`docs/integrari/VITIM-AI.md`,
`tests/Feature/Core/VitimConnectorTest.php`). Sursa conectorului: `Aerodeck112/vitim`, `connectors/laravel/`.

## Pași (în `./`)

1. `config/services.php`:

   ```php
   'vitim' => [
       'code' => env('VITIM_CONNECTION_CODE'),
       'remote_fixes' => env('VITIM_REMOTE_FIXES', true),
       'except' => [], // căi publice pe care HTML-ul nu se atinge (vezi mai jos)
   ],
   ```

2. `.env.example`: `VITIM_CONNECTION_CODE=` (gol). Codul real se pune doar în `.env` de pe server, de către echipa
   VITIM; conține secretul site-ului și nu intră niciodată în depozit.
3. `routes/web.php`: `\App\Support\Vitim::routes();`
4. `bootstrap/app.php`, la `withMiddleware`: `$middleware->web(append: [\App\Support\Vitim::class]);`
5. Scheduler (`routes/console.php` sau `withSchedule`):
   `Schedule::call(fn () => \App\Support\Vitim::heartbeat())->hourly()->name('vitim-semnal')->withoutOverlapping(5);`
6. Opțional, după regulile de mai jos: `{{ \App\Support\Vitim::widget() }}` în layoutul public și
   `\App\Support\Vitim::lead([...])` în controllerele formularelor.
7. Un test în suita proiectului, după modelul din Sevalia: cererea semnată trece fără CSRF, cea nesemnată primește
   401, paginile de administrare și cele ale utilizatorilor autentificați rămân neatinse.
8. Rulează toate testele proiectului, apoi include schimbarea în următorul pachet de actualizare, cu un rând în
   jurnalul de modificări.

## De verificat în acest proiect

- Verifică dacă proiectul servește deja `/llms.txt`. Dacă da, cheamă `Vitim::routes(llms: false)`.
- Completează `except` cu orice cale publică ce afișează date personale și nu este marcată „noindex” (cont de client, coș, finalizare comandă, linkuri personale).
- Conectorul nu atinge niciodată: `admin/*`, `panou/*`, `control/*`, `dashboard/*`, `api/*`, `cont/*`, `livewire/*`,
  `filament/*`, paginile marcate „noindex” și paginile afișate unui utilizator autentificat.
- **Date personale.** Comenzile și conturile clienților rămân în platformă. `Vitim::lead()` se folosește doar la formularele de contact, cu mențiune în politica de confidențialitate și cu `marketing_consent` trimis doar când omul a bifat explicit acordul.

## Siguranță

- Comenzile vin la `POST /vitim/command`, semnate cu secretul site-ului, valabile 5 minute, acceptate o singură dată.
  Orice acțiune din afara listei este refuzată: conectorul nu rulează cod, nu schimbă parole, nu atinge baza de date.
- Starea remedierilor stă în `storage/app/vitim.json`; ștergerea fișierului le oprește. `VITIM_REMOTE_FIXES=false`
  oprește de tot comenzile de la distanță.
- Fără `VITIM_CONNECTION_CODE`, conectorul nu face nimic.

După instalare și lansare, șterge sarcina deschisă din `CLAUDE.md` și schimbă starea de la începutul acestui fișier.
