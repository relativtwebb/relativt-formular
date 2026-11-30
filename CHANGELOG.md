# Ändringslogg

Formatet följer [Keep a Changelog](https://keepachangelog.com/sv/1.1.0/).
Versionerna följer [semantisk versionshantering](https://semver.org/lang/sv/).

## [1.18.0] – 2026-11-30

Nytt: **cookie-samtycket i inskicket.** Per formulär, **av som standard**, och bara på sajter med Relativt Cookie Consent. Ett formulär som inte slår på det är oförändrat. Regressionstestet mot 1.15.0 är grönt utan cookie-pluginet, med cookie-pluginet och inställningen av (identiskt), och med inställningen på (identiskt när exakt tilläggen nedan plockats bort).

### Tillagt
- **Inställningen Spara besökarens cookie-samtycke** (`xf_cookie_consent`) under Inställningar → Lagring, av som standard. Den visas bara när Relativt Cookie Consent är aktivt. Den följer med i JSON-exporten bara när den är på, så att exporten av befintliga formulär är oförändrad.
- **Besökarens cookie-samtycke sparas med inskicket** när inställningen är på. När inskicket kommer in läses samtyckeskakan `relativt_cookie_consent` på servern, och statistik och marknadsföring sparas var för sig som *Godkänt*, *Nekat* eller *Inget val* (kakan saknas, är oläslig eller gäller en äldre samtyckesversion än sajtens). I första hand med cookie-pluginets `rcc_get_consent()` (1.4.0+), annars med samma regler som formulärets skript.
- **Inskicket i wp-admin:** tabellen *Cookie-samtycke* under metadatan.
- **CSV-exporten:** kolumnerna *Cookie-samtycke statistik* och *Cookie-samtycke marknadsföring*, allra sist (efter *Sidtitel* och *Post-ID*), och bara om något av de exporterade inskicken har samtycket. Inskick utan får tomma celler.
- **Integritetsexporten:** två rader, *Cookie-samtycke statistik* och *Cookie-samtycke marknadsföring*, för inskick som har samtycket.
- **Filtret `relativt_form_store_cookie_consent`** körs bara när inställningen är på. Det kan stänga av sparandet, men inte slå på det för ett formulär med inställningen av.
- `Relativt_Form::COOKIE_CONSENT_META` (`_xf_cookie_consent`), `COOKIE_CONSENT_CATEGORIES`, `COOKIE_CONSENT_STATES`, `cookie_consent_enabled()`, `cookie_consent_record()` och `cookie_consent_display()`.
- Tester: 317 nya server-assertions, varav två nya regressionsvarv mot 1.15.0 med Relativt Cookie Consent aktivt: med inställningen av (`php tests/regression-snapshots.php rcc`) och på (`rcc-pa`).

### Ändrat
- `register_fields()`: inställningen läggs efter *Koppla inskicket till sidan*, bara med Relativt Cookie Consent.
- `Relativt_Form_Portability`: `xf_cookie_consent` i vitlistan och bland de inställningar som bara exporteras när de är på.
- `rest_submit()` sparar samtycket efter `_xf_mail_ok`, bara när inskicket sparas, inställningen är på och Relativt Cookie Consent är aktivt.
- `render_entry_box()`, `export_csv()` och `privacy_data()` lägger till samtycket sist, bara för inskick som har det.

### Att veta
- **Mailet, webhookens JSON och `$meta`** (även i `relativt_form_submitted`) är oförändrade. Samtycket ligger i ett eget metafält.
- **Inskick från en annan domän** (headless, `Origin` skiljer sig från sajtens) sparar inget samtycke – samtyckeskakan följer inte med dit. Filtret slår på det.
- **Det som visas styrs av inskicken,** inte av om cookie-pluginet är aktivt just då. Tas cookie-pluginet bort visar äldre inskick fortfarande sitt samtycke.
- **Integrationer som läser CSV-exporten** får två nya kolumner sist när ett formulär har inställningen på.
- Inskick sparade före 1.18.0 har inget samtycke, och det går inte att ta fram i efterhand.

## [1.17.0] – 2026-11-18

Nytt: **webhook per formulär.** Av som standard. Ett formulär som inte slår på den är oförändrat, och regressionstestet mot 1.15.0 är grönt. How-to: [docs/webhook.md](docs/webhook.md).

### Tillagt
- **Fliken Webhook** i formuläret: **Skicka inskick till en webhook** (av som standard), **Adress** (bara `https`), ett valfritt **eget huvud** (namn och värde) för en delad hemlighet, och **Skicka testinskick**.
- **Datan:** `POST` med JSON:
  - `form_id`, `form_title`
  - `submission_id` (`null` utan lagring)
  - `submitted_at` (ISO 8601 med sajtens tidszon)
  - `fields` (fältnyckel → tekniskt värde, flerval som lista)
  - `fields_display` (fältnyckel → visningsvärde)
  - `meta`: `page`, `post_id`, `post_title`, `landing`, `referrer`, `consent`, `utm` (objekt) och `ip` bara om den sparas

  Dolda fält och överhoppade steg tas inte med, som i mejlet.
- **Ordningen spara → mejl → webhook.** Första försöket görs efter att svaret skickats till besökaren: i `shutdown`, efter `fastcgi_finish_request()` eller `litespeed_finish_request()`, och annars via WP-Cron när inskicket sparas. Timeout 10 sekunder, inga omdirigeringar, `wp_safe_remote_post()`.
- **Ett omförsök** efter fem minuter via WP-Cron vid nätverksfel eller en svarskod utanför 2xx.
- **Status på inskicket** (*Skickad*, *Väntar*, *Misslyckades*), med tidpunkt, svarskod, antal försök och fel. Den syns i inskickslistan under Mail och i inskicket, som också har knappen **Skicka om**. Varje försök skickar exakt samma JSON-text, som sparas på inskicket.
- **Utan lagring:** ett försök, och ett misslyckande loggas till PHP:s fellogg.
- **Testinskick:** exempeldata med formulärets riktiga fältnycklar och `"test": true`, till den sparade adressen, genom samma filter som ett riktigt inskick.
- **Filtren `relativt_form_webhook_payload`** (`$data`, `$form_id`, `$values`, `$meta`; `null` = skicka inte) och **`relativt_form_webhook_args`** (`$args`, `$form_id`, `$data`; timeouten hålls inom 1–10 sekunder).
- **Integritet:** när något formulär har webhooken på får WordPress förslag till integritetspolicy ett avsnitt om det.
- Klassen `Relativt_Form_Webhook` i `includes/class-relativt-form-webhook.php`. WP-Cron-kroken `relativt_form_webhook`.
- `docs/webhook.md`, med ett komplett exempel för Zapier, som också följer med i zip-filen.
- Tester: 92 nya server-assertions, varav körningen med `litespeed_finish_request()` sker i en egen process (`tests/webhook-finish-request.php`), och 4 nya webbläsartester (`tests/webhook.spec.js` mot `demo-webhook.html`): adressen och hemligheten når aldrig webbläsaren.

### Ändrat
- `rest_submit()` anropar webhooken sist, efter `relativt_form_submitted`. Utan webhook görs ingenting.
- Inskickslistans Mail-kolumn och inskicksvyn visar webhookens status, men bara för inskick som har en.
- Avaktivering och avinstallation tar bort väntande webhookförsök ur WP-Cron.
- JSON-exporten tar med webhookens adress och huvudnamn när de är satta, men aldrig av/på eller hemligheten.
- Testriggen: `wp_safe_remote_post()`, `wp_schedule_single_event()`, `wp_date()`, `wp_safe_redirect()`, `wp_die()` och `wp_add_privacy_policy_content()`.

### Att veta
- **WP-Cron behöver trafik.** Med `DISABLE_WP_CRON` krävs ett cron-jobb på servern, annars blir inskicken stående på *Väntar*. Se docs/webhook.md.
- **Ett importerat formulär har webhooken av.** Slå på den och fyll i hemligheten. En databaskopia tar däremot med allt – stäng av webhooken på staging efter en kopia från produktion.
- På en server utan finish-funktion och med lagring av görs försöket i slutet av anropet, och besökaren väntar på det i högst 10 sekunder.
- Det som skickats vidare raderas inte av WordPress integritetsverktyg.

## [1.16.0] – 2026-11-18

Nytt: **dynamiska alternativ och sidkontext.** Sajtens kod kan fylla alternativen i ett val-fält och spärra enskilda alternativ, och formuläret kan veta vilken sida det står på. Båda är **av som standard**. Ett formulär som inte slås på, på en sajt som inte använder filtret, är oförändrat: markup, skriptets konfiguration, REST-svar, mejl, sparat inskick, CSV-rad, inskicksvyn, integritetsexporten och JSON-exporten jämförs mot 1.15.0 i ett nytt regressionstest. How-to: [docs/dynamiska-alternativ.md](docs/dynamiska-alternativ.md).

### Tillagt
- **Inställningen Koppla inskicket till sidan** (`xf_post_context`) under Inställningar → Lagring, av som standard. När den är på och formuläret står på en publik enskild post:
  - får formuläret ett dolt fält, `_xf_post`, med post-ID:t och en HMAC-signatur över formulär-ID och post-ID. Signaturen är densamma för alla besökare och tål sidcache.
  - kontrollerar servern signaturen och att posten fortfarande är publik. Saknas fältet (markup från 1.15.0), är signaturen fel eller posten avpublicerad blir post-ID:t 0. Det blir aldrig ett fel.
  - får `$body` i `relativt_form_errors` och `relativt_form_values` nyckeln `post_id`.
  - får `$meta` nycklarna `post_title` (läst på servern) och `post_id`, och de syns i mailet (efter *Skickat från*), i inskicksvyn, i integritetsexporten och som kolumnerna *Sidtitel* och *Post-ID* sist i CSV-exporten.
- **Filtret `relativt_form_field_choices`** (`$list`, `$field`, `$form_id`, `$context`) för Rullista, Radioknappar, Val-knappar och Flerval. `$list` är fältets alternativ som `[ 'value', 'label', 'disabled' ]`, och `$context` är `[ 'post_id', 'phase' ]`. Filtret körs när formuläret ritas ut (`render`), när ett inskick valideras (`validate`) och när `GET /form` svarar (`definition`, alltid post-ID 0). Ändrar filtret ingenting är fältet orört.
- **Spärrade alternativ.** `'disabled' => true` ger `disabled` på `<option>`/`<input>` och klassen `is-disabled` på `<option>`, på etiketten (radio, val-knappar) eller på `label.xf-check` (flerval). Ett spärrat alternativ förväljs aldrig, varken av standardvärdet, ett shortcode-attribut eller en URL-parameter. CSS-variabeln `--xf-disabled-opacity` (standard `0.45`).
- **Servervalidering mot den filtrerade listan**, för posten inskicket kom från. Värden som inte finns ger `choice` som förut. Ett spärrat värde ger det nya felet **`choice_disabled`** (*Alternativet går inte längre att välja.*), som går att byta med `relativt_form_messages` och översätta i Polylang. Flerval rensar okända värden som förut, men ett spärrat värde ger fel.
- `GET /form/{id}`: fält med spärrade alternativ får nyckeln `disabled_choices`.
- `Relativt_Form::server_message_defaults()`, `Relativt_Form::POST_FIELD` och `post_context_enabled()`.
- `docs/dynamiska-alternativ.md`, med ett komplett exempel som läser en ACF-repeater och tömmer LiteSpeed-cachen, och som följer med i zip-filen.
- Tester: `tests/regression-snapshots.php` och `tests/fixtures/regression-1.15.0.json` (facit från 1.15.0-koden för kontaktformulär, alla fälttyper, villkor, mottagarregler, flersteg, bekräftelsefält, Turnstile, samtyckesruta, kampanjdata med och utan klick-id, utan lagring och Polylang), 89 nya server-assertions för funktionerna, 268 för regressionen mot 1.15.0 och 28 nya webbläsartester (`tests/dynamic.spec.js` mot `demo-dynamic.html`, `demo-dynamic-115.html` med JS:en från 1.15.0 och `demo-dynamic-steps.html`).

### Ändrat
- `validate()` tar ett tredje, valfritt argument: post-ID:t (standard 0).
- `messages()` bygger på en ny privat `all_messages()`. Filtret `relativt_form_messages` får därför även nyckeln `choice_disabled`, men `messages()` – och därmed skriptets konfiguration och `GET /form` – har exakt samma nycklar som förut.
- Polylang: texten för `choice_disabled` registreras sist i gruppen Relativt Formulär.
- JSON-exporten tar bara med `xf_post_context` när den är på, så att exporten av befintliga formulär är oförändrad.
- I JS hoppar URL-förvalet (`setValue()`) över spärrade alternativ. Utan spärrade alternativ är beteendet oförändrat.
- Testriggen: `get_the_title()` kan svara olika per post, och `is_singular()`, `get_queried_object_id()` och `is_post_publicly_viewable()` finns.

### Att veta
- **Töm sidcachen när du slår på inställningen.** Sidor som cachats innan saknar kontextfältet och skickar in med post-ID 0. För ett formulär med alternativ som beror på sidan betyder det att listan vid validering är tom, och inskicket avvisas med `choice`.
- **Byts sajtens salter** blir signaturerna i cachade sidor ogiltiga, och inskicken får post-ID 0 tills cachen byggs om.
- En cachad sida kan visa en inaktuell lista; valideringen avgör. Töm cachen för sidan när underlaget ändras.
- Använd `$context['post_id']` i filtret, aldrig `get_the_ID()`: vid inskicket finns ingen global post.
- Headless-frontends får ingen sidkontext; `GET /form` kör filtret med post-ID 0.
- Fältnyckeln `_xf_post` är reserverad.
- Ingen ändring av hur formulär lagras och inga migreringar.

## [1.15.0] – 2026-11-16

Nytt: **stöd för flerspråkiga sajter**, med eller utan Polylang. **Sajter med ett språk och utan Polylang beter sig som i 1.14.0** – samma markup, samma texter och samma REST-svar, vilket ett nytt facit-test bevakar. How-to: [docs/flersprakiga-sajter.md](docs/flersprakiga-sajter.md).

Modellen är som förut ett formulär per språk (JSON-export och import). Det nya gäller texterna som inte hör till något formulär, och att fel från servern nu kommer på sidans språk.

### Tillagt
- **Sidans språk följer med REST-anropen.** `relativtFormConfig` får nyckeln `lang` (Polylangs språkkod om Polylang finns, annars `determine_locale()`), och skriptet skickar den med både `/token` och `/submit`. Servern växlar till språket innan texterna tas fram och återställer det efteråt, även om något kastar. Fel från spärrarna (`toofast`, `rate`, `nonce`, Turnstile), valideringsfelen och tacktexterna kommer därmed på samma språk som sidan. Tidigare kom de på sajtens standardspråk.
- **Språkuppgiften valideras.** Med Polylang måste den vara en av sajtens språkkoder (`pll_languages_list()`), utan Polylang måste den se ut som en WordPress-locale. Ett ogiltigt eller saknat värde ignoreras, och anropet beter sig då som i 1.14.0.
- **Lagring och notismail sker på sajtens eget språk.** WordPress språk återställs innan inskicket sparas och mailas, eftersom mailet går till mottagaren.
- **Översättning utan kod i Polylang.** Alla texter i `messages()`, stegräknarens mall och motorns fallbacks (*Skicka*, *Skickar…*, *Tack!*, *Något gick fel.*, *Nästa*, *Tillbaka*, *Okänt formulär.*, *Ogiltig begäran.*) registreras i gruppen **Relativt Formulär** under Språk → Översättningar och skrivs ut via `pll__()`, med den svenska texten som fallback. Det gäller även de av sajtens standardvärden som är besökartext: knapptexterna, tackrubrik, tacktext, tack-sidans URL, felmeddelande och samtyckestext.
- **`wpml-config.xml`** i pluginets rot, som pekar ut samma nycklar i alternativet `relativt_form_defaults`. Polylang läser filen och flyttar med översättningen när en standardtext ändras.
- **Filtret `relativt_form_messages` får `$lang` och `$form_id`** som andra och tredje argument: `apply_filters( 'relativt_form_messages', $messages, $lang, $form_id )`. `$form_id` är `0` för texterna i skriptets konfiguration, som delas av alla formulär på sidan. **Callbacks med ett argument fungerar oförändrade.**
- **Tydlig ordning:** originaltexten → Polylangs översättning → filtret. Filtret körs sist och vinner alltid. Detsamma gäller `relativt_form_step_counter`.
- Headless: `GET /form/{id}` tar emot `?lang=` och svarar då med `messages`, fallbacks och stegräknarens mall på det språket.
- `Relativt_Form::message_defaults()` (originaltexterna före översättning och filter) och klassen `Relativt_Form_I18n` i `includes/class-relativt-form-i18n.php`.
- `docs/flersprakiga-sajter.md`, som också följer med i zip-filen.
- Tester: `tests/fixtures/i18n-1.14.0.json` och `tests/i18n-snapshots.php` (facit för sajter utan Polylang), `tests/polylang-mock.php`, 221 nya server-assertions och 44 nya webbläsartester (`tests/i18n.spec.js` mot `demo-i18n-sv.html` och `demo-i18n-en.html`).

### Ändrat
- `rest_submit()` tar fram svaret vid lyckat inskick och felmeddelandet för ett misslyckat *före* lagring och mail i stället för efter. Det är en följd av att språket återställs däremellan. Ordningen på filtren och svaren är oförändrade.
- Testriggen: `apply_filters()` och `do_action()` ger nu, som WordPress, en callback bara så många argument som den registrerats för.
- Testerna går rent på PHP 8.5: `setAccessible()` anropas bara före 8.1, där det behövs, och facit-skriptet som körs i en egen process skriver varningar till stderr i stället för in i sin JSON.

### Att veta
- **Formulärets egna texter översätts aldrig av Polylang.** Översättningarna gäller bara det formuläret lämnar tomt – fallbacks och standardvärden. Formulären är fortfarande inte översättningsbara inlägg; varje språk har sitt eget formulär.
- **Ange tack-sida per formulär** på flerspråkiga sajter, så att besökaren hamnar på tack-sidan i rätt språk.
- **Töm sidcachen efter uppdateringen** på flerspråkiga sajter. En cachad sida saknar `lang` i konfigurationen och får fel på standardspråket som förut, tills den byggs om.
- Parametern heter `lang` eftersom Polylang (3.3+) själv läser en parameter med det namnet i REST-anrop och sätter aktuellt språk från den. Motorn gör dessutom växlingen själv, så att den också fungerar med äldre versioner och när två språk delar locale. Vilka delar av Polylang som används, och varför, står överst i `includes/class-relativt-form-i18n.php`. Provkört mot Polylang 3.9.2 på WordPress 6.8.
- `/token` får en parameter till men är lika lite cachebart som förut: den unika `_`-parametern, `cache: 'no-store'` och no-cache-headerna från 1.12.2 är kvar.
- Landsnamnen i telefonfältets landsväljare, notismailets fasta texter och wp-admin är fortfarande på svenska. Landsnamnen kan bytas med `relativt_form_phone_countries`.
- Ingen ändring av hur formulär lagras och inga migreringar.

## [1.14.0] – 2026-11-12

Nytt: **flerstegsformulär**. Av som standard. **Formulär som inte slås på är byte för byte oförändrade**, vilket ett nytt facit-test bevakar. How-to: [docs/flerstegsformular.md](docs/flerstegsformular.md).

### Tillagt
- Fälttypen **Nytt steg (flerstegsformulär)**. Ett nytt steg börjar vid varje sådan rad. Etiketten blir stegets rubrik, hjälptexten en ingress, och ett villkor på raden hoppar över hela steget. Platshållare, Visa etikett, Förvalt värde, Obligatoriskt och Bredd döljs i byggaren för typen, och en förklaring visas.
- Fliken **Inställningar → Steg** med reglaget **Flerstegsformulär** (av som standard) samt, när det är på: **Rubrik för första steget**, **Stegindikator** (stapel och text / bara text / ingen), **Animation mellan stegen** (glid och tona / tona / ingen), **Text på Nästa- och Tillbaka-knappen** och **Ikon i Nästa- och Tillbaka-knappen** (samma ikonväljare som skicka-knappen).
- **Validering per steg.** Nästa kontrollerar det aktuella steget med samma regler som servern. Tillbaka kontrollerar ingenting. Enter i ett fält före sista steget betyder Nästa. Ett serverfel i ett tidigare steg byter till det steget och flyttar fokus till fältet.
- **Överhoppade steg.** Ett steg hoppas över när dess villkor inte är uppfyllt, eller när alla dess fält är dolda av sina egna villkor. Det räknas inte i indikatorn, och dess fält skickas inte med. **Servern** hoppar över samma fält (`step_gates()`), så ett manipulerat inskick kan inte få med dem.
- **Animationer** med CSS-variablerna `--xf-step-duration`, `--xf-step-distance` och `--xf-step-easing`, egna keyframes via klasserna `is-leaving`/`is-entering`, och JS-eventen `relativt-form:step-leave` (med `waitUntil()` för t.ex. GSAP) och `relativt-form:step` (även för spårning av avhopp). Animationen stängs av vid `prefers-reduced-motion`.
- Sidan scrollar tillbaka till formuläret vid stegbyte om det scrollat ur bild (`--xf-step-scroll-offset` för fasta menyer).
- Tillgänglighet: varje steg är en grupp med rubriken som namn, fokus flyttas till det nya steget, och indikatorns text är en `aria-live`-region (även när indikatorn är dold).
- Ikonerna **Standard (pil vänster)** (standardpilen spegelvänd, förval på Tillbaka), **Pil vänster**, **Vinkel vänster**, **Dubbel vinkel vänster** och **Pil i cirkel, vänster**. De går att välja även för skicka-knappen.
- Filtren `relativt_form_step_button_class`, `relativt_form_step_button_text_class`, `relativt_form_step_button_icon_class` (Nästa ärver skicka-knappens temaklasser som standard), `relativt_form_step_icon` och `relativt_form_step_counter`.
- Admin-notiser på formulärets redigeringsskärm: reglaget på utan två steg, stegrader med reglaget av, och ett steg som styrs av ett fält i samma eller ett senare steg.
- Headless: `GET /form/{id}` får nyckeln `multistep` (texter, ikoner, indikator, animation, räknarens mall) och stegraderna som typen `step`, men **bara** för flerstegsformulär.
- De nya inställningarna följer med i JSON-exporten och godkänns vid import.
- `docs/flerstegsformular.md`, som också följer med i zip-filen.
- Tester: `tests/fixtures/render-1.13.0.json` och `tests/render-snapshots.php` (facit för befintliga formulär), 97 nya server-assertions och 68 nya webbläsartester (`tests/multistep.spec.js` mot `demo-multistep.html`).

### Att veta
- Med reglaget av visas stegrader som vanliga rubriker, och i `GET /form/{id}` har de typen `heading`. En headless-frontend byggd före 1.14.0 ser alltså aldrig typen `step`. Slår ni på flerstegsläget för ett formulär som en headless-frontend renderar måste frontenden hantera typen.
- I ett flerstegsformulär renderas Turnstile först i sista steget, utan klassen `cf-turnstile`. Övriga formulär renderar widgeten som förut.
- Ingenting sparas förrän besökaren skickar i sista steget. Delinskick, "fortsätt senare" och webbläsarens bakåtknapp mellan stegen ingår inte.
- En formulärexport med stegrader som importeras på en sajt med äldre version tappar stegraderna (okänd fälttyp utan nyckel hoppas över). Uppdatera mottagarsajten först.

## [1.13.0] – 2026-11-05

Ny fälttyp: **Bekräftelse (upprepa fält)**, för t.ex. *Bekräfta e-post*. **Formulär som inte rörs är oförändrade.**

### Tillagt
- Fälttypen **Bekräftelse (upprepa fält)** med valet **Ska stämma med** i byggaren. Väljaren listar formulärets text-, e-post-, telefon-, URL-, nummer- och datumfält.
- Bekräftelsen **ärver från originalet**: typ (och därmed tangentbord och inbyggd validering), autofyll, landsväljare och förvalt land, och om fältet är obligatoriskt. Saknar bekräftelsen ett eget villkor ärver den originalets. Obligatoriskt och Förvalt värde döljs i byggaren för typen; förval från shortcode eller URL fylls aldrig i.
- Kontrollen görs i webbläsaren och på servern med samma regler (`confirm_key()` / `confirmKey()`): kantmellanrum räknas inte, flera mellanrum räknas som ett, e-post utan skillnad på versaler, telefon och URL normaliserade, övrigt exakt. Bekräftelsen kontrolleras efter alla andra fält, så ordningen i formuläret spelar ingen roll. Har originalet ett eget fel, eller är det dolt, säger bekräftelsen ingenting.
- Meddelandet **`confirm`** (*Stämmer inte överens. Kontrollera att du skrivit likadant båda gångerna.*), filtrerbart med `relativt_form_messages` och med i `GET /form/{id}`.
- `confirm` (originalets nyckel) och `confirm_type` (originalets typ, tom om originalet saknas) i `GET /form/{id}`. `confirm` följer med i JSON-exporten och godkänns vid import.
- Fältkartan i sidokolumnen visar vad bekräftelsen bekräftar, eller att den saknar ett giltigt original.

### Att veta
- Bekräftelsen **sparas aldrig**: den finns inte i mailet, i det sparade inskicket, i CSV-exporten eller i statistiken, och kan inte väljas i villkor eller mottagarregler.
- Ett bekräftelsefält som pekar på ett borttaget fält, på sig självt eller på en textruta ritas inte ut. Ett nytt original måste sparas en gång innan det går att välja.
- Klistra in är inte blockerat. Det skulle stoppa lösenordshanterare och hjälpmedel men inte felskrivningar som redan står i originalet.

## [1.12.2] – 2026-10-26

Rättar felet **"Sessionen har gått ut. Ladda om sidan och försök igen."** som utloggade besökare kunde få vid inskick på sajter med sid-, REST- eller CDN-cache. Inga nya funktioner.

### Rättat
- **Token-svaret cachas inte längre.** `GET /token` skickar `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Pragma: no-cache`, ett utgånget `Expires` och `X-LiteSpeed-Cache-Control: no-cache`, sätter `DONOTCACHEPAGE` och anropar LiteSpeed Cache-kroken `litespeed_control_set_nocache`. Tidigare saknade svaret cache-headers för utloggade. LiteSpeed Cache cachar REST-svar som standard och serverade då samma nonce till alla besökare. En nonce gäller bara 12–24 timmar, så när den cachade var äldre än så avvisades varje inskick med `nonce`. JS:ens omförsök (ny token, en gång) fick samma gamla svar från cachen och föll också.
- Felet syntes aldrig vid test, eftersom cacheprogram går förbi inloggade användare – de får alltid en färsk token. Även ett test i inkognitofönster kan lyckas så länge den cachade token är ung.
- **JS-anropet till `/token` får en unik parameter (`&_=<tid>`) och `cache: 'no-store'`**, så att inte heller en cache, CDN eller proxy som struntar i serverns headers kan servera ett gammalt svar.

### Att veta
- Uppdatera pluginet och töm sedan sajtens cache (Purge All), så att ett redan cachat token-svar försvinner. Ett undantag för `/wp-json/relativt-form/` i cacheprogrammet behövs inte längre men skadar inte.
- Har sajten en annan cache framför servern (CDN, värdens egen cache) räcker `no-store` i regel, eftersom den respekteras av de flesta. Gör den inte det hjälper den unika parametern i JS-anropet.
- Headless: ett eget frontend som hämtar `/token` bör också lägga en unik parameter och `cache: 'no-store'` på anropet. Servern skickar rätt headers, men en egen proxy mellan frontend och WordPress kan fortfarande cacha.

## [1.12.1] – 2026-10-23

Säkerhetsrättning efter en genomgång av koden. Inga nya funktioner.

### Ändrat
- **Uppdateraren kontrollerar paketet.** Zippen hämtas bara från `github.com` under det egna repots sökväg (https, ingen port eller användaruppgift i adressen), och installeras bara om dess SHA-256 stämmer med releasen. Summan hämtas ur raden `SHA256: …` sist i release-texten (som `release.yml` skriver dit) och ur GitHubs egen summa för tillgången; finns båda måste de vara lika. Stämmer något inte avbryts uppdateringen med ett fel och den nedladdade filen raderas. GitHubs zipball används aldrig.
- **Formulär som inte är publicerade tar inte emot inskick.** `GET /token` och `POST /submit` svarar 404 för utkast, väntande, privata, schemalagda och borttagna formulär, precis som `GET /form/{id}` redan gjorde. Tidigare gick det att skicka till ett ofärdigt formulär genom att gissa dess id, vilket sparade inskicket och mailade formulärets mottagare.
- Mailets ämnesrad rensas från radbrytningar. Ämnet byggs av besökardata (`{fältnyckel}`), och en textruta behåller radbrytningar.
- Statistiken läser inskickens metadata med `allowed_classes => false`. Datat är alltid arrayer som pluginet själv sparat, så ingenting ändras för befintliga inskick.

### Att veta
- **Kontrollera formulärstatus före uppdateringen.** Ett formulär som ligger som *utkast* men är inbäddat på en publik sida slutar fungera: shortcoden ritar inte längre ut det för besökare (redaktörer ser en notis) och inskick avvisas. Publicera formuläret. Lista dem med `wp post list --post_type=relativt_form --post_status=draft,pending,private,future --fields=ID,post_title,post_status`.
- Importerade formulär skapas som utkast och måste publiceras innan de visas.
- **Gäller från och med nästa uppdatering.** Sajter som kör 1.12.0 uppdateras till 1.12.1 med den gamla uppdateraren, som inte kontrollerar summan. Skyddet börjar gälla för uppdateringen *efter* 1.12.1.
- En release utan bifogad zip, utan `SHA256:`-rad eller med en zip utanför repots sökväg erbjuds inte som uppdatering. Flyttas repot till ett nytt namn måste `RELATIVT_FORM_REPO` följa med, annars slutar uppdateringarna tyst.

## [1.12.0] – 2026-10-19

Telefonfält kan få en **landsväljare**. **Formulär som inte rörs är oförändrade** – valet är av som standard.

### Tillagt
- **Landsväljare** på fälttypen Telefon i byggaren: en rullista med flagga och landsnummer framför numret, och numret förifyllt med landsnumret (`+46 `). **Förvalt land** väljs per fält (Sverige om inget anges).
- Byter besökaren land byts landsnumret i fältet och numret behålls. Skriver besökaren själv ett annat landsnummer, eller webbläsaren autofyller ett helt nummer, följer rullistan och flaggan med.
- Numret skickas som `+<landsnummer><nummer>` utan mellanrum. Nollan före abonnentnumret tas bort (`+44 07946 …` blir `+447946…`), utom för Italien där nollan ingår. Står bara landsnumret kvar räknas fältet som tomt. Servern validerar med samma `normalize_phone()` som förut, så svenska nummer sparas fortfarande i formen `0701234567`.
- Filtren **`relativt_form_phone_countries`** (lägg till, ta bort eller sortera om länder: `'NO' => [ 'name' => 'Norge', 'dial' => '47' ]`) och **`relativt_form_phone_default_country`** (standardland, `'SE'`).
- `phone_country` och `phone_default` följer med i JSON-exporten och i `GET /form/{id}`.
- CSS-variabeln **`--xf-phone-divider`** för linjen mellan landsväljaren och numret.

### Att veta
- Rullistan är en vanlig `<select>` utan namn som ligger osynlig över flaggan, så tangentbord, skärmläsare och mobilens egen väljare fungerar. I listan står landsnamnet först (`Danmark (+45)`) så att skriv-för-att-välja fungerar.
- Windows ritar flaggemojis som två bokstäver (`SE`) i stället för en flagga. Det läses som landskoden och väljaren fungerar, men ser inte likadant ut som på Mac och mobil.

## [1.11.0] – 2026-10-16

Fält kan nu få **tredjedels bredd** – tre fält på samma rad.

### Tillagt
- **Bredd → Tredjedels bredd (1/3)** på varje fält i byggaren. Klassen
  `.xf-field--third` följer med i markupen, och `third` följer med i
  JSON-exporten och godkänns vid import.

### Ändrat
- Rutnätet `.xf-grid` har nu sex kolumner i stället för två: hel bredd spänner
  över sex, halv över tre, tredjedel över två. **Utseendet för befintliga
  formulär är oförändrat**, men en sajt som själv skrivit över
  `grid-template-columns` på `.xf-grid` eller `grid-column` på
  `.xf-field--half` behöver justeras mot de nya talen.
- På smala skärmar (under 768 px) är tredjedelsfält, precis som halva fält,
  fortfarande hela bredden.

## [1.10.0] – 2026-10-16

Ikonväljare för skicka-knappen. **Formulär som inte rörs ser exakt likadana ut
som förut** – förvalet är samma pil som alltid.

### Tillagt
- **Ikonväljare under Texter → Ikon i knappen.** Ett rutnät med 35 vanliga
  ikoner ur [Lucide](https://lucide.dev) (pilar, skicka, brev, bock, telefon,
  kalender, ladda ner, varukorg m.fl.), standardpilen och **Ingen ikon** för en
  knapp med bara text. Ikonerna är inbyggda som SVG – ingen begäran till tredje
  part vid sidvisning.
- **`--xf-icon-stroke`** (standard `2`) för linjetjockleken på ikonerna ur
  Lucide.
- **Tredje argumentet till filtret `relativt_form_submit_icon`:** ikonens
  nyckel (`$icon_key`). Filtret får nu det valda SVG:t som utgångsvärde och
  vinner fortfarande över valet i byggaren.
- Valet följer med i JSON-exporten som `xf_submit_icon` – en nyckel, aldrig
  SVG-kod. En okänd nyckel ger standardpilen.
- `includes/LUCIDE-LICENSE.txt` (ISC, och MIT för Feather-ikonerna) följer med
  i zip-filen.

### Ändrat
- SVG-vitlistan för knappikonen släpper nu igenom `stroke-linecap`,
  `stroke-linejoin` och `ry`, som linjeikonerna behöver.

## [1.9.0] – 2026-10-14

Krokar för tillägg som bygger på motorn, t.ex. ett beställningsformulär med
varukorg. **Utan lyssnare fungerar formulären exakt som förut** – nyttolasten,
valideringen, mailet och det sparade inskicket är oförändrade.

### Tillagt
- **JS-eventet `relativt-form:payload`** sänds på formulärets rot (bubblar)
  precis före inskicket. Lyssnare kan lägga egen data i
  `e.detail.payload.extra`. Servern skickar `extra` vidare till filtren nedan.
- **Filtret `relativt_form_errors`** (`$errors`, `$form_id`, `$body`) efter
  motorns egen validering. Ett tillägg kan stoppa inskicket med egna fel.
- **Filtret `relativt_form_values`** (`$values`, `$form_id`, `$body`) innan
  inskicket sparas och mailas. Tillagda rader följer med i mailet, det sparade
  inskicket, CSV-exporten och integritetsexporten.
- **Filtret `relativt_form_mail_body`** (`$html`, `$form_id`, `$values`,
  `$meta`) för hela mailets HTML.
- **Åtgärden `relativt_form_submitted`** (`$form_id`, `$values`, `$meta`,
  `$entry_id`, `$sent`) efter ett lyckat inskick.

### Ändrat
- **Ett 422-fel med en nyckel som inte är ett fält visas under formuläret**
  (i `.xf-form-error`). Tidigare hamnade det vid samtyckesrutan, eller
  syntes inte alls när formuläret saknade samtyckesruta.

## [1.8.2] – 2026-10-14

### Rättat
- **Formulärets ACF-fält syns inte längre i sidbyggarnas fältlistor.**
  Oxygens dynamiska data (och andra verktyg som läser alla ACF-grupper via
  `acf_get_field_groups()`) listade formulärens inställningar – Mottagare,
  Ämnesrad, Tack-text, Skydd osv. – som valbara fält på hela sajten.
  Grupperna `group_xf_fields` och `group_xf_settings` tas nu bort ur
  listan överallt utom
  - på formulärens egna skärmar i wp-admin, och
  - i ACF:s egna AJAX-anrop (skärmkontroll, validering).

  Fälten själva finns kvar och läses som förut via fältnyckeln, så
  rendering, inskick, statistik, export och import påverkas inte.

## [1.8.1] – 2026-10-05

### Tillagt
- **`id` och `name` på `<form>`, så att formulär går att skilja åt i GA4.**
  GA4:s förbättrade mätning läser attributen som `form_id` och `form_name`
  i `form_start` och `form_submit`; tidigare saknades båda och `form_id`
  kom in tomt.
  - `id` är `relativt-formular-<post-ID>`, t.ex. `relativt-formular-12597`,
    och ändras inte när titeln ändras.
  - Visas samma formulär flera gånger på en sida (t.ex. i en modal) får de
    följande förekomsterna ändelsen `-2`, `-3` osv., så att id:t förblir unikt.
  - `name` är formulärets titel.

## [1.8.0] – 2026-10-02

Integritet och tillgänglighet. Formulären fungerar som förut för besökarna,
men två standardvärden ändras – se **Ändrat**.

### Rättat
- **Samtyckesversionen i Relativt Cookie Consent respekteras alltid.** När
  cookie-pluginets skript inte hunnit köras läste formuläret samtyckeskakan
  direkt, utan att kontrollera versionen. Efter en höjd samtyckesversion
  kunde `xf_src` då skrivas fast besökaren inte samtyckt på nytt. Nu:
  - samtycket läses med `window.rcc.getConsent()`, som bortser från
    inaktuella samtycken; formuläret väntar på cookie-pluginets API
    (`rcc_ready`, annars tills sidan laddat färdigt) i stället för att läsa
    kakan direkt;
  - körs cookie-pluginets skript aldrig läses kakan direkt, men bara om
    versionen stämmer med sajtens (`rccConsentVersion`, skickas från PHP).
    Okänd version räknas som inget samtycke.

### Ändrat
- **Klick-id följer bara med inskicket med samtycke.** `gclid` och `fbclid`
  skickas med ett inskick bara om besökaren samtyckt till kategorin för
  klick-id (normalt marknadsföring) när formuläret skickas. Före 1.8.0 hölls
  de utanför kakan men skickades ändå med inskicket från landningssidan, och
  sparades då i databasen och i mailet tillsammans med namn och
  e-postadress. UTM-parametrar, landningssida och hänvisare följer med som
  förut. Statistikens kort Annonsklick och kanalerna för betald trafik kan
  därför visa färre inskick än annonsplattformen.
- **IP-adressen sparas inte längre som standard.** Valet *Spara IP-adress*
  är av för nya formulär. Formulär som sparats tidigare behåller sitt val –
  gå igenom dem och stäng av där IP-adressen inte behövs. Frekvensspärren
  fungerar oförändrat.
- **Gallring för formulär utan värde.** Ett formulär som saknar ett sparat
  värde för *Radera inskick efter (dagar)* gallras nu efter 365 dagar – det
  byggaren redan visade som standard. Tidigare betydde ett saknat värde
  "radera aldrig". Gäller i praktiken bara formulär som aldrig sparats i
  byggaren, t.ex. importerade från en mycket gammal export. Ett uttryckligt
  0 betyder fortfarande aldrig.

### Nytt
- **WordPress integritetsverktyg.** Inskicken ingår i *Verktyg → Exportera
  personuppgifter* och *Radera personuppgifter*. Ett inskick hittas om
  adressen står i något av formulärets e-postfält (inte bara det första),
  oavsett versaler; en adress som bara nämns i ett meddelande räknas inte.
  Raderingen tar bort inskicken helt. Filtret `relativt_form_privacy_erase`
  håller kvar inskick som måste sparas, och de redovisas i verktyget.
- **Samtyckesrutan sparas med inskicket.** Med *Kräv ikryssad ruta* sparas
  *Godkänt:* och samtyckestexten som gällde, och visas i inskicket, mailet,
  CSV-exporten och personuppgiftsexporten. Samtyckestexten läses aldrig in
  på statistiksidan.
- **Fältvalet Autofyll** (`autocomplete`, WCAG 1.3.5) för text, e-post,
  telefon och URL. *Automatiskt* (standard) sätter e-post, telefon och URL
  efter typen och textfält efter nyckeln – `namn`, `foretag`, `fornamn`,
  `efternamn`, `titel`, `adress`, `postnummer`, `ort`, `land` m.fl. – så
  befintliga formulär får attributet utan att öppnas. Okända fält får inget.
  Valet följer med i JSON-export/import, och headless-definitionen har det
  färdiga värdet i `autocomplete`.

### Tester
- 46 nya serverassertions (543 totalt): autofyll (gissning, uttryckligt
  val, Inget, rensning av okända värden, rendering, headless, export),
  IP och gallring som standard, samtyckesbeviset, integritetsverktygen
  (sökning, flera e-postfält, falska träffar, export, radering, kvarhållna
  inskick, evig loop), samtyckesversionen i konfigurationen.
- 7 nya Playwright-tester (160 totalt): samtyckesversion med och utan
  cookie-pluginets API, API som laddas efter formulärskriptet, klick-id i
  inskicket med och utan samtycke, autofyll. `withRcc` efterliknar nu
  cookie-pluginets API med versionskontroll.

## [1.7.0] – 2026-10-02

> **Beteendeändring – läs före uppdatering.** På sajter **utan**
> samtyckesverktyg skrivs kampanjkakan `xf_src` inte längre. Före 1.7.0
> skrevs den direkt i standardläget `auto` när inget samtyckesverktyg fanns;
> det är fel standard på en EU-sajt. Nu hålls attributionen bara i minnet:
> ett inskick från landningssidan får kampanjen, men den följer inte med
> till nästa sida. En befintlig `xf_src` från en äldre version tas bort vid
> nästa sidvisning.
>
> Sajter med Relativt Cookie Consent berörs bara av den nya kategoriregeln
> för klick-id nedan. Den som vill ha det gamla beteendet – kakan skrivs
> alltid, med klick-id – sätter läget `always`:
>
> ```php
> add_filter( 'relativt_form_utm_cookie', fn() => 'always' );
> ```

### Ändrat
- **Klick-id kräver samtycke till marknadsföring.** `gclid` och `fbclid` är
  annonsplattformarnas identifierare för ett enskilt klick, så samtycke till
  statistik räcker inte längre för dem:
  - UTM-parametrar, landningssida och hänvisande sida: statistik **eller**
    marknadsföring, som förut;
  - `gclid` och `fbclid`: bara marknadsföring. Utan det hålls de i minnet på
    sidan (ett inskick därifrån får dem) och tas bort ur en befintlig kaka.
- **Samma regel när samtycket ändras**, även vid nedgradering från
  marknadsföring till bara statistik: kakan skrivs om utan klick-id, med
  oförändrad livslängd. Det kakan inte längre får innehålla läses inte heller
  ur den, och avskalade värden kommer inte tillbaka om samtycket ges igen.
- Kakans livslängd räknas från när kampanjen fångades, inte från senaste
  skrivningen – en omskrivning förlänger den aldrig.
- **Utan samtyckesverktyg skrivs kakan inte** (se rutan ovan).

### Nytt
- **Filtret `relativt_form_consent_categories`** styr kategorierna för
  kakans två delar, `attribution` och `click_ids` (någon kategori i listan
  räcker). En del som saknas behåller standardvärdet; en tom lista betyder
  att delen aldrig sparas.
- **WP Consent API.** Är API:et aktivt läses samtycket med `wp_has_consent()`
  och följs via `wp_listen_for_consent_change`. Kakan registreras med
  `wp_add_cookie_info()` (kategori: den första för attributionen, normalt
  `statistics`), och pluginet förklarar sig kompatibelt
  (`wp_consent_api_registered_…`). API:et utan samtyckestyp – alltså utan
  något samtyckesverktyg som kopplat in sig – räknas inte: då svarar
  `wp_has_consent()` ja på allt, och det svaret används inte.
- **Generell JS-krok för egna samtyckeslösningar:**
  `window.relativtFormConsent = (kategori) => true/false`, och händelsen
  `relativt-form:consent` när samtycket ändras (`detail` kan bära beskedet
  direkt, t.ex. `{ statistics: true, marketing: false }`). Kroken får
  definieras efter formulärskriptet.
- **Prioritet:** Relativt Cookie Consent, sedan WP Consent API, sedan
  JS-kroken. Det första som finns gäller.
- `window.relativtForm.consent()` visar läge, verktyg och vad kakan får
  innehålla – för felsökning av en samtyckesintegration.

### Tekniskt
- WP Consent API:s skript köas med mycket hög prioritet och körs efter
  formulärskriptet. Därför avgörs "inget samtyckesverktyg" först när sidan
  laddat färdigt; fram till dess lämnas kakan orörd och attributionen hålls i
  minnet. PHP skickar `wpConsentApi: true` så att skriptet vet att det ska
  vänta.
- Ett samtyckesverktyg som kastar fel tolkas aldrig som ja.

### Tester
- 18 nya serverassertions (497 totalt): kategorierna i konfigurationen,
  filtret del för del, tom lista, ogiltiga filtervärden, WP Consent
  API-flaggan, `wp_add_cookie_info` med och utan API:et, kompatibilitets-
  förklaringen.
- 14 nya Playwright-tester (146 totalt med desktop och mobil): statistik
  respektive marknadsföring, nedgradering med oförändrad livslängd,
  återkallat samtycke mellan sidladdningar, filtrerade kategorier, inget
  samtyckesverktyg, gammal kaka, `always`, WP Consent API (med och utan
  samtyckestyp, laddat efter formulärskriptet), JS-kroken, trasig krok och
  prioritetsordningen. De befintliga UTM-testerna körs nu med samtycke.

## [1.6.1] – 2026-10-02

### Ändrat
- **Restrad i topplistorna.** Andelarna räknas på alla inskick i perioden,
  men listorna visade bara inskick som hade ett värde – "google.com 56 %"
  och ingenting om de andra 44 procenten. Listor som inte täcker alla inskick
  får nu en grå sista rad med resten:
  - Hänvisande webbplatser → *Ingen extern webbplats*, med en förklaring
    (direkttrafik, okänd källa eller trafik från sajten själv);
  - `utm_source` / `utm_medium` / `utm_campaign` → *Utan utm_…*;
  - Annonsklick → *Utan annonsklick*;
  - Landningssidor och Skickat från → *Uppgift saknas*;
  - följda fält → *Ej besvarat* (samma mekanism som i 1.6.0).
- Restraden står alltid sist, kapas aldrig bort och har ingen stapel – den
  är ingen kategori bland de andra, och i skalan krympte den de riktiga
  staplarna till streck. Staplarna skalas mot listans största riktiga värde.
- "Visar N av M" räknar nu de rader som faktiskt visas.
- Kanaler, Per formulär, Enhet och Webbläsare täcker alltid alla inskick och
  får ingen restrad.
- Cacheversionen höjd.

### Tester
- Restraden per lista, att andelarna summerar till 100 %, att den står kvar
  när listan kapas, "Visar 9 av 14", och en lista helt utan värden
  (479 serverassertions). Playwright-korten väljs nu på exakt rubrik.

## [1.6.0] – 2026-10-02

Ingenting ändras förrän någon slår på det nya fältvalet. Formulär sparade före
1.6.0 saknar nyckeln och beter sig som förut.

### Nytt
- **Fältvalet Visa i statistiken.** Finns för rullista, val-knappar,
  radioknappar, flerval, kryssruta och dolt fält (`Relativt_Form::STATS_TYPES`).
  Av som standard. `get_fields()` kontrollerar typen igen, så ett fält som
  byter typ till fritext slutar räknas även om valet ligger kvar sparat.
- **Formulär → Statistik → Formulärsvar.** Ett kort per följt fält med
  fördelningen av svaren under perioden:
  - val räknas på det tekniska värdet och visas med dagens etikett, så en
    omdöpt etikett inte delar upp statistiken; borttagna val visas med
    etiketten som sparades med inskicket;
  - flerval ger en rad per val (andelarna kan summera över 100 %);
  - **Ej besvarat** (grå stapel) för tomma fält och fält dolda av villkor –
    andelarna räknas på alla inskick från formuläret;
  - med *Alla formulär* står formulärets namn i kortets rubrik;
  - utan följda fält visar sektionen var valet slås på.
- Valet följer med i JSON-export/import. Det tas bort ur det publika
  headless-endpointet – det är en admininställning, inte en del av formuläret.
- Fältkartan i sidokolumnen märker följda fält med "i statistiken".

### Integritet
- `_xf_values` läses bara när minst ett fält följs, och reduceras direkt vid
  inläsningen till de följda fälten. Namn, e-post och fritext lämnar aldrig
  inläsningen. Utan följda fält är frågorna exakt som i 1.5.2.
- Dolda fält kapas till 100 tecken i statistiken.

### Tester
- 29 nya serverassertions (470 totalt): fältvalet och vilka typer det visas
  för, att fritext aldrig kan följas, export, etikettlogiken (omdöpta och
  borttagna val, flerval, kryssruta, dolda fält), att `_xf_values` bara läses
  när något följs och att namn/e-post aldrig följer med, fördelning och
  Ej besvarat, cachebrytning när ett fält slås på, sektionen på sidan.
- Statistikdemon följer två fält; Playwright kontrollerar korten.

## [1.5.2] – 2026-10-02

### Ändrat
- **Statistik → Kampanjer redovisar klick-id för sig.** Andelen med
  kampanjdata räknade redan `gclid` och `fbclid`, men korten visade bara
  UTM-taggar. Ett inskick som kom via Google Ads automatiska taggning eller en
  Facebook-länk – med klick-id men utan en enda UTM-tagg – syntes därför i
  "38 av 100" men inte i något kort, och korten stod tomma.
  - Raden under rubriken delar upp siffran: *"38 av 100 inskick har
    kampanjdata – 12 med UTM-taggar och 26 med bara annonsklick-id
    (gclid/fbclid)."*
  - Nytt kort **Annonsklick** med antal inskick per klick-id, och en
    påminnelse om att `fbclid` följer med alla länkar från Facebook och
    Instagram, inte bara annonser.
  - Tomma UTM-kort säger *"Inga UTM-taggade inskick. N inskick har bara
    annonsklick-id"* i stället för bara "Inga uppgifter under perioden".
- Cacheversionen höjd, så att rapporter cachade av 1.5.0/1.5.1 byggs om.

### Tester
- Nya assertions för uppdelningen och för just fallet ovan: bara klick-id,
  inga UTM-taggar (441 totalt). Playwright kontrollerar det nya kortet.

## [1.5.1] – 2026-10-02

### Ändrat
- `includes/class-relativt-form-stats.php` läses bara in när `is_admin()` är
  sant. Statistiksidan har ingen logik utanför wp-admin, så besökarnas
  sidvisningar slipper läsa in filen (46 kB, ungefär 1,5 ms per sidvisning
  på servrar utan opcache). Ingen ändring i funktion.

### Tester
- Serversviten bevisar att klassen saknas på frontend och, i en egen
  PHP-process, att den startas och hänger på `admin_menu` i wp-admin
  (433 assertions).

## [1.5.0] – 2026-10-02

Ingenting ändras i formulären, mailen, REST-API:et eller den data som sparas
med varje inskick. Det nya är en sida som läser det som redan finns.

### Nytt
- **Formulär → Statistik.** Sammanställer metadatan från sparade inskick för
  vald period (7/30/90 dagar, 12 månader, i år, alla sparade inskick eller
  eget intervall) och ett eller alla formulär:
  - nyckeltal: antal inskick mot föregående period (”I år” mot samma datum i
    fjol), snitt per vecka, andel med kampanjdata och misslyckade notismail
    med länk till de drabbade inskicken;
  - inskick över tid per dag, vecka eller månad, med verktygstips per stapel
    och tabellvy – en vecka eller månad som perioden bara delvis täcker säger
    det i stället för att se ut som ett ras;
  - kanaler (betald sök, betald social, övriga annonser, organisk sök, social,
    AI-assistenter, e-post, övriga kampanjer, hänvisning, direkt/okänd),
    inskick per formulär, enhet och webbläsare (appwebbläsare som LinkedIns
    räknas för sig);
  - topplistor för `utm_source`, `utm_medium`, `utm_campaign`, hänvisande
    webbplatser, landningssidor och sidorna formuläret skickades från;
  - veckodag × klockslag i sajtens tidszon.
- Filtret `relativt_form_stats_channel( $channel, $meta )` för sajter med
  egna utm-konventioner.
- `Relativt_Form::stores_entries()` och `retention_days()` – samma tolkning
  av lagring och gallring som motorn själv använder.

### Detaljer
- Sidan säger vad siffrorna inte täcker: formulär som inte sparar inskick, och
  gallring som redan tagit bort början av perioden.
- Inga personuppgifter visas. Fältvärden och e-post läses aldrig ur
  databasen, IP-adressen i metadatan släpps direkt vid inläsningen och user
  agent används bara för enhetstyp och webbläsare.
- Inskicken läses med egna frågor i batcher om 500, bläddrade på id i stället
  för OFFSET, och bara metanycklarna `_xf_form_id`, `_xf_meta` och
  `_xf_mail_ok` hämtas. Jämförelseperioden räknas med `COUNT(*)`.
- Sammanställningen cachas i sex timmar. Cachenyckeln innehåller antal och
  högsta id bland de sparade inskicken plus senast skrivna mailstatus, så ett
  nytt eller gallrat inskick syns direkt – även på sajter med beständig
  objektcache, där `wp_count_posts()` inte märker gallringen – och ett
  inskick vars mail fortfarande skickas fryses inte halvfärdigt i cachen.
- Eget intervall hålls mellan år 2000 och i dag och kapas till tio år.
- Diagrammen är inline-SVG och CSS – inga externa skript i wp-admin.
- Kräver samma behörighet som inskickslistan (`edit_pages`).

### Tester
- 115 nya serverassertions (432 totalt): kanalklassning, enhet/webbläsare,
  sidnycklar, perioder och jämförelseperioder, ISO-veckor över årsskiftet, skottdagen,
  orimliga intervall, PHP-tidszon som inte är UTC, axelns skalsteg,
  sammanställningen, batchläsning med id-bokmärke mot en
  testdatabas som filtrerar på riktigt, att IP, e-post och fältvärden aldrig
  följer med, cache och cachebrytning (nytt, gallrat, mailstatus), escaping av
  kampanjvärden och hänvisare, täckningsnotisen.
- Ny demo `demo-stats.html` (`tests/build-stats-demo.php`) och fyra
  Playwright-tester (118 totalt, desktop och mobil): rendering, periodväljaren,
  verktygstips och tabellvy, ingen sidledsscroll på mobil.

## [1.4.0] – 2026-10-01

Ingenting ändras för sajter som inte slår på Turnstile. Nyttolasten,
svarsformaten, shortcode-markupen, CSS-standardvärdena och exportens befintliga
nycklar är oförändrade, och formulär sparade före 1.4.0 saknar den nya
nyckeln och beter sig som förut.

### Nytt
- **Headless: `GET /wp-json/relativt-form/v1/form/<id>`.** Publikt endpoint
  med formulärdefinitionen – fälten som `get_fields()` returnerar dem
  (rubriker inräknade; `choices` alltid ett JSON-objekt), knapp-, tack- och samtyckestexter via samma kedja som
  renderaren (formulär → Standardvärden → kodens fallback), meddelandena
  *efter* filtret `relativt_form_messages`, honungsfältets namn,
  Turnstile-läget och sajtens REST-rot. En frontend som renderar formuläret
  själv behöver alltså inte definiera fälten en gång till. Bara publicerade
  formulär svarar (annars 404). Svaret byggs av en uttrycklig lista:
  mottagare, regler, avsändare, ämnesrad, lagringsval och nycklar följer
  aldrig med.
- **Cloudflare Turnstile**, avstängt som standard. Kryssrutan **Kräv
  Turnstile** under formulärets nya flik Skydd; nycklarna under Formulär →
  Standardvärden eller som konstanterna `RELATIVT_FORM_TURNSTILE_SITE_KEY` /
  `RELATIVT_FORM_TURNSTILE_SECRET` i `wp-config.php`, som vinner över
  databasen. Secret renderas aldrig i HTML. Kryssat men en nyckel saknas:
  formuläret skickas som vanligt, utan Turnstile, och en admin-notis säger
  vilken nyckel som saknas.
- Servern verifierar token (`turnstile` eller widgetens eget
  `cf-turnstile-response` i nyttolasten) mot siteverify *efter* honungsfälla,
  nonce, tidsspärr och frekvensspärr – så att JS:ens tysta omsändning efter
  `toofast` inte bränner engångstoken. Avslag: `403 { code: "turnstile" }`
  med den nya meddelandenyckeln `turnstile`. `remoteip` går genom
  `relativt_form_client_ip`.
- **Fail open när Cloudflare inte går att nå** (nätverksfel, timeout, svar
  som inte är JSON): inskicket släpps igenom med 1.3.0:s skydd, felet loggas
  via `error_log` och syns som admin-notis tills en verifiering lyckas igen.
  Ett uttryckligt `success: false` från Cloudflare avvisar alltid; avvisas
  själva secret loggas det och syns också i admin.
- Shortcode-läget: widgeten renderas ovanför knappen, `api.js` laddas
  `async defer` bara på sidor där ett formulär kräver det. JS kräver token
  innan sändning, skickar den med och återställer widgeten efter varje
  misslyckat svar. Flera formulär på samma sida har varsin widget.
- `xf_turnstile` följer med i export/import. Nycklarna gör det inte.
  `uninstall.php` tar bort nycklarna tillsammans med övriga alternativ.

### Dokumentation
- Ny README-sektion **Headless: rendera formuläret själv** med flödet,
  CORS (WordPress-kärnan räcker), proxy-varningen och ett TypeScript-exempel.
  Testantalen i README var inaktuella och är rättade.

### Tester
- 317 serverassertions (från 217): definitionsendpointet (innehåll,
  fallback-kedjan, 404 för utkast, läckagetest som letar efter både
  nycklarnas namn och värden), Turnstile av/på/utan nycklar, giltig och
  ogiltig token, ordningen (toofast, nonce, frekvensspärr och honungsfälla
  anropar aldrig siteverify), fail open med loggning, konstanterna före
  databasen (i en egen PHP-process), att secret aldrig renderas.
- 110 Playwright-tester (från 94): widgeten renderas, token följer med,
  inget inskick utan token, återställning efter 422 och 403 men inte vid
  tyst toofast-omsändning, två formulär med varsin widget. Cloudflares
  api.js stubbas i demon, så CI inte beror på nätverket.

## [1.3.0] – 2026-09-21

### Nytt
- **Fältvalet "Visa etikett".** Ikryssad som standard i fältbyggaren; kryssas
  den ur döljs fältets etikett på sajten. Gäller alla fälttyper utom
  Rubrik/avdelare, där etiketten är hela innehållet.
- Döljningen är rent visuell (en `xf-sr-only`-klass), inte en DOM-borttagning:
  etiketten ligger kvar för skärmläsare, och gruppfältens (val-knappar,
  radio, flerval) `aria-labelledby` fortsätter peka på ett riktigt namn. En
  dold kryssruta-etikett förblir sin `<label>`:s klickyta.
- Bakåtkompatibelt: formulär sparade före 1.3.0 saknar helt den nya nyckeln
  och visar sina etiketter precis som innan uppdateringen.
- Följer med i export/import av formulärdefinitioner (portabilitetens
  vitlista).

### Tester
- 217 serverassertions (från 208), plus tre nya Playwright-tester som via
  role/name-lokatorer verifierar att textfält, kryssrutor och gruppfält
  behåller sitt tillgängliga namn när etiketten är avstängd.

## [1.2.0] – 2026-09-09

### Nytt
- **Fälttypen URL.** Renderas som `<input type="url">` (rätt tangentbord på
  mobil, webbläsarens inbyggda formathjälp) och valideras/normaliseras
  server- och klientsidan precis som e-post och telefon: saknas schemat
  läggs `https://` på automatiskt, så "linkedin.com/in/namn" sparas som en
  riktig, klickbar länk i stället för en trasig relativ sådan.
- **URL-fält renderas som en klickbar länk i notismejlet.** Tidigare skrevs
  alla fältvärden ut som ren text i mailet – ett URL-fält blir nu en
  `<a href>` istället, så mottagaren kan klicka sig rakt till t.ex. en
  kandidats LinkedIn-profil.
- Ny publik metod `normalize_url()`, samma mönster som `normalize_phone()`.
  Speglad i `relativt-formular.js` som `normalizeUrl()`.

### Tester
- 208 serverassertions (från 195). Nytt: normalisering av giltiga och
  ogiltiga webbadresser (saknat schema, tom host, ren text) samt att
  URL-fält faktiskt renderas som `<a href>` i mailkroppen.

## [1.1.3] – 2026-09-03

### Rättat
- **Fälttypen Dolt fält skickades aldrig med i inskicket.** Fältet
  renderades korrekt med sitt värde (t.ex. från ett shortcode-attribut),
  men nyttolasten hoppade över alla fält med dold wrapper – skyddet som
  finns för att *villkorsdolda* fält inte ska skickas träffade även typen
  Dolt fält, som bär samma hidden-attribut. Värdet nådde därför aldrig
  mail, ämnesrad, inskicksvy eller CSV. Nu avgör enbart fältets villkor
  om det deltar i inskicket. Buggen har funnits sedan 1.0.0.

### Tester
- 195 serverassertions och 88 webbläsartester. Testformuläret har nu ett
  dolt fält med värde satt via shortcode-attribut, och regressionen täcks
  i båda leden: värdet valideras, når ämnesraden och skickas från riktig
  webbläsare.

## [1.1.2] – 2026-09-02

### Ändrat – standardutseendet, SYNS på sajterna
Standard-CSS:en har städats utifrån verklig användning på kundsajt. Sajter
som förlitat sig på de gamla standardvärdena ser skillnad efter
uppdateringen:

- **Skicka-knappen är innehållsbred på desktop**; full bredd först under
  768px. Alltid full bredd = `width: 100%` från sajtens CSS.
- **Ingen `!important` i utseende-regler.** Sajtens CSS vinner nu med
  vanlig specificitet. Kvar bara i funktionsregler som aldrig ska stylas:
  honungsfällans döljning, villkorsdolda fält, fälttypen Dolt fält,
  builder-läget och reducerad rörelse.
- **Typografiska tyckanden borttagna**: ingen `text-transform: uppercase`
  och ingen `letter-spacing` på etiketter och knapp – formuläret ärver
  sajtens typografi rakt av. Variabeln `--xf-label-spacing` är borttagen.
  Knappens textstorlek följer `--xf-input-size` i stället för hårdkodade
  14px.
- **Kryssrutor centreras mot sin text** (radioalternativ toppjusteras som
  förut, eftersom deras etiketter kan vara långa), plus en justering för
  Oxygen-teman som ritar egen bock med `::after`.

## [1.1.1] – 2026-09-02

### Nytt
- **Tack-sida per formulär.** Nytt fält "Tack-sida (URL)" under fliken
  Texter: fylls det i skickas besökaren dit efter lyckat inskick i stället
  för att tack-rutan visas – gjort för konverteringsspårning i GA4/Ads.
  Kan även sättas som sajtgemensamt standardvärde; formulärets eget värde
  vinner. Följer med i export/import. Knappen behåller "Skickar…" tills
  sidbytet sker, så dubbelinskick inte hinner ske.

### Dokumentation
- Nytt README-avsnitt **Tidszon**: tidsstämplarna följer sajtens
  tidszonsinställning, precis som resten av WordPress. Rätt datum men fel
  klockslag betyder att sajten står kvar på UTC (standard på en ny
  installation) – ställ Inställningar → Allmänt → Tidszon till Stockholm.

### Tester
- 192 serverassertions och 86 webbläsartester; tack-sidans hela väg från
  inställning till omdirigering testas i riktig webbläsare.

## [1.1.0] – 2026-08-31

### Rättat
- **Uppdateraren pekade på ett repo som inte finns** (`relativt/…` i stället
  för `relativtwebb/…`), så kundsajter erbjöds aldrig några uppdateringar.
  Samma URL rättad i pluginheadern och readme.txt.
- **Tidsspärren åt riktiga inskick.** Ett inskick inom tre sekunder fick
  fejkad succé – besökaren såg "Tack!" men inget skickades och inget sparades.
  Med webbläsarens autofyll var det fullt möjligt att vara så snabb. Spärren
  svarar nu med ett mjukt fel (`425`, kod `toofast`) som JS tyst gör om efter
  väntetiden; besökaren märker ingenting, boten får ett fel i stället för en
  succé.
- Tack-rutan har `tabindex="-1"` så att fokusflytten vid tack-läget faktiskt
  sker – tidigare var `focus()` en tyst no-op och skärmläsare lämnades kvar i
  det dolda formuläret.
- Export och import ger ett begripligt besked i stället för en vit sida när
  ACF Pro saknas.
- Datumvalideringen använder `checkdate()` – `2026-13-45` matchade tidigare
  mönstret och släpptes igenom.
- Gallringen tömmer hela backloggen i batchar i stället för att stanna vid
  200 inskick per formulär och dygn.

### Säkerhet
- CSV-exporten skyddar mot formelinjektion: celler som börjar med `=`, `+`,
  `-` eller `@` prefixas med apostrof så att Excel läser dem som text.
- Nytt filter `relativt_form_client_ip` för sajter bakom Cloudflare/proxy –
  utan det delade alla besökare proxyns IP och därmed samma frekvensspärr.
- Ny länkspärr: textrutor med fler än tre länkar avvisas (filtret
  `relativt_form_max_links` justerar taket, `0` stänger av). Speglad i JS.

### Nytt
- **Kampanjkakan respekterar samtycke.** Finns Relativt Cookie Consent på
  sajten skrivs `xf_src` först när besökaren godkänt statistik eller
  marknadsföring, tas bort vid återkallat samtycke, och skrivs i efterhand
  när samtycket kommer. Utan samtyckesverktyg är beteendet som i 1.0.
  Filtret `relativt_form_utm_cookie` (`auto`/`always`/`never`) styr.
- Hjälptext per fält i byggaren – renderaren stödde den redan, nu finns
  fältet. Följer med i export/import.
- Varning i formulär- och inskicksvyerna när mail inte kunnat skickas, med
  länk till de drabbade inskicken (`?xf_mail=failed`).
- Alla besökartexter kan bytas via filtret `relativt_form_messages` – samma
  lista driver PHP och JS, så klient och server säger alltid samma sak.
- Uppdateraren skickar med `requires_php`, så en framtida version med högre
  PHP-krav inte erbjuds servrar som inte klarar den.
- Utgången nonce gör om inskicket automatiskt med ny token i stället för att
  be besökaren trycka igen.

### Tillgänglighet
- Fel kopplas till fältet med `aria-invalid` och `aria-describedby` (även
  hjälptexten), val-knapps- och radiogrupper får sitt namn via
  `aria-labelledby`, flervalsgrupper `role="group"`, och obligatoriska
  flervalsgrupper valideras nu även i klienten via `data-xf-required`.

### Byggkedjan
- `release.yml` kräver att taggen matchar Version-headern, konstanten
  `RELATIVT_FORM_VERSION` **och** `Stable tag` i readme.txt. Klasskonstanten
  `Relativt_Form::VERSION` är borttagen – huvudfilens konstant är enda källan,
  och det är den som cache-bustar CSS/JS.

### Dokumentation
- Nytt avsnitt **Styla formuläret** i README: tre nivåer (skriv över
  CSS-variablerna, låt knappen ärva temats utseende, stäng av stilmallen
  helt), komplett variabeltabell, uppdateringssäkra kodexempel och hur
  enskilda formulär får eget utseende (`data-xf-form`-selektorn,
  shortcodens `class`-attribut, formulär-id:t i knappfiltren).
  CSS-filens gamla "justera här"-instruktioner är omskrivna – nu när
  auto-uppdateringarna fungerar skrivs pluginets filer över vid varje
  release, så all anpassning ska ske från sajtens egen CSS.

### Tester
- 187 serverassertions (från 146) och 82 webbläsartester (från 64). Nytt:
  hela REST-inskicksflödet körs rakt igenom i riggen (honungsfälla, nonce,
  signatur, tidsspärr, frekvensspärr, lagring, mail), den tysta omsändningen
  och samtyckeslägena testas i riktig webbläsare, och definitionscachen kan
  tömmas så att testerna mäter koden i stället för cachen.

## [1.0.0] – 2026-08-27

Första releasen.

### Ingår
- Formulärbyggare i wp-admin byggd på ACF Pro. Varje formulär får en egen
  shortcode, och shortcode-attribut kan förvälja värden per sida.
- Villkorliga fält som utvärderas på servern, så att formuläret ser likadant
  ut med och utan JavaScript.
- Mottagarregler som träffar på både etikett och tekniskt värde.
- Validering av e-post och telefon, spegelvänd mellan PHP och JavaScript.
- Spamskydd utan CAPTCHA: honungsfälla, HMAC-signerad tidsstämpel med minsta
  tid, och frekvensspärr per IP.
- UTM-attribution via förstapartskaka.
- Inskickslagring med konfigurerbar gallring och CSV-export.
- Export och import av formulärdefinitioner som JSON, med vitlistad import.
- Inställningssida för globala standardvärden som nya formulär ärver.
- Uppdateringar från publikt GitHub-repo, direkt i wp-admin.
- Filter för att skjuta in temats egna knappklasser och byta eller ta bort
  knappikonen.
- Admin-notis när ACF Pro saknas, i stället för att ingenting händer.
- `uninstall.php` som medvetet inte raderar data utan att bli tillsagd.

### Tester
- 146 serverassertions och 64 webbläsartester, alla gröna.
