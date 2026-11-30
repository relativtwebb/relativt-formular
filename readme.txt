=== Relativt Formulär ===
Contributors: relativt
Requires at least: 6.0
Tested up to: 6.8
Requires PHP: 8.0
Stable tag: 1.18.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Formulärmotor för WordPress. Bygg formulär i wp-admin, varje formulär får en egen shortcode.

== Description ==

Formulärbyggare med villkorliga fält som utvärderas på servern, mottagarregler,
validering av e-post, telefon och URL, spamskydd utan CAPTCHA (valfritt med
Cloudflare Turnstile), UTM-attribution, inskickslagring med gallring, export
och import av formulär mellan sajter, statistik över inskicken samt ett REST-API
för headless-frontends.

Kräver Advanced Custom Fields Pro.

Fullständig dokumentation: https://github.com/relativtwebb/relativt-formular

== Upgrade Notice ==

= 1.18.0 =
Inga åtgärder för befintliga formulär. Cookie-samtycket i inskicket är av
som standard och slås på per formulär.

= 1.17.0 =
Inga åtgärder för befintliga formulär. Webhooken är av som standard. Den som
slår på den på en sajt med DISABLE_WP_CRON behöver ett cron-jobb för
omförsöken.

= 1.16.0 =
Inga åtgärder för befintliga formulär. Slår du på "Koppla inskicket till
sidan" i ett formulär: töm sidcachen efteråt.

= 1.15.0 =
Flerspråkiga sajter: töm sidcachen efter uppdateringen, så att sidorna får
med sitt språk till formulärets skript. Sajter med ett språk behöver inte
göra något.

= 1.8.0 =
Klick-id (gclid, fbclid) följer bara med inskick när besökaren samtyckt till
marknadsföring. IP-adressen sparas inte längre som standard i nya formulär.

= 1.7.0 =
Utan samtyckesverktyg skrivs kampanjkakan inte längre. Se CHANGELOG för hur
det gamla beteendet behålls.

== Changelog ==

= 1.18.0 =
Cookie-samtycket i inskicket. Med Relativt Cookie Consent på sajten kan ett
formulär spara besökarens val för statistik och marknadsföring (godkänt,
nekat eller inget val) med inskicket. Det visas i inskicket, CSV-exporten
och integritetsexporten, inte i mailet eller webhooken. Av som standard;
befintliga formulär är oförändrade.

= 1.17.0 =
Webhook per formulär: inskicket som JSON till en https-adress, t.ex. Zapier,
efter mailet och efter svaret till besökaren. Ett omförsök via WP-Cron,
status på inskicket, Skicka om och testinskick. Av som standard; befintliga
formulär är oförändrade. Se docs/webhook.md.

= 1.16.0 =
Dynamiska alternativ och sidkontext. Sajtens kod kan fylla alternativen i
val-fält och spärra enskilda alternativ via filtret
relativt_form_field_choices; servern validerar mot samma lista. Inställningen
"Koppla inskicket till sidan" lägger sidtitel och post-ID i mailet, inskicket
och CSV-exporten. Båda av som standard; befintliga formulär är oförändrade.
Se docs/dynamiska-alternativ.md.

= 1.15.0 =
Stöd för flerspråkiga sajter. Sidans språk följer med REST-anropen, så fel
från servern kommer på samma språk som sidan. Med Polylang översätts
felmeddelanden, stegräknaren, fallbacks och sajtens standardtexter under
Språk → Översättningar. Filtret relativt_form_messages får språk och
formulär-id. Sajter utan Polylang är oförändrade. Se
docs/flersprakiga-sajter.md.

= 1.14.0 =
Flerstegsformulär: dela formuläret i steg med Nästa och Tillbaka, validering
per steg, villkor på steg, stegindikator, animationer och ikoner på
knapparna. Av som standard. Befintliga formulär är byte för byte
oförändrade. Se docs/flerstegsformular.md.

= 1.13.0 =
Ny fälttyp Bekräftelse (upprepa fält), t.ex. Bekräfta e-post. Får typ,
tangentbord och autofyll från fältet den upprepar, kontrolleras i webbläsaren
och på servern och sparas aldrig. Befintliga formulär är oförändrade.

= 1.12.2 =
Rättar "Sessionen har gått ut" för utloggade besökare på sajter med sid-,
REST- eller CDN-cache. Token-svaret cachas inte längre. Se CHANGELOG.

= 1.12.1 =
Säkerhetsrättning. Uppdateraren installerar bara en zip från GitHub vars
SHA-256 stämmer med releasen. Formulär som inte är publicerade tar inte
längre emot inskick (och visas inte för besökare). Se CHANGELOG.

= 1.12.0 =
Telefonfält kan få landsväljare: en rullista med flagga och landsnummer
framför numret. Av som standard, så befintliga formulär är oförändrade.

= 1.11.0 =
Fält kan få tredjedels bredd (tre per rad). Rutnätet har nu sex kolumner;
befintliga formulär ser likadana ut, men sajter som skrivit över
.xf-grid eller .xf-field--half i egen CSS behöver justeras. Se CHANGELOG.

= 1.10.0 =
Ikonväljare för skicka-knappen: 35 vanliga ikoner ur Lucide, standardpilen
eller ingen ikon. Formulär som inte rörs ser exakt likadana ut som förut.

= 1.9.0 =
Krokar för tillägg som bygger på motorn: filtren relativt_form_errors,
relativt_form_values och relativt_form_mail_body, åtgärden
relativt_form_submitted och JS-eventet relativt-form:payload. Utan lyssnare
fungerar formulären exakt som förut.

= 1.8.2 =
Formulärets ACF-fält (Mottagare, Ämnesrad, Tack-text m.fl.) syns inte
längre som valbara fält i sidbyggare som listar alla ACF-grupper, t.ex.
Oxygens dynamiska data. De visas bara i formulärredigeraren.

= 1.8.1 =
Formulärets <form>-element får id (relativt-formular-<post-ID>) och name
(formulärets titel), så att GA4 kan skilja formulär åt via form_id och
form_name. Förekommer samma formulär flera gånger på en sida får id:t en
löpnummer-ändelse.

= 1.8.0 =
Inskicken ingår i WordPress verktyg för export och radering av
personuppgifter. Samtyckesrutan sparas med texten som gällde. Nytt fältval
Autofyll (autocomplete, WCAG 1.3.5) som också gissar rätt för befintliga
fält som Namn och Företag. Klick-id (gclid, fbclid) följer bara med inskick
med samtycke till marknadsföring. IP-adressen sparas inte som standard i nya
formulär. Rättat: en höjd samtyckesversion i Relativt Cookie Consent
respekteras även när cookie-pluginets skript laddas sent.

= 1.7.0 =
BETEENDEÄNDRING: på sajter utan samtyckesverktyg skrivs kampanjkakan xf_src
inte längre – attributionen hålls bara i minnet på landningssidan, och en
befintlig kaka tas bort. Vill ni ha det gamla beteendet: filtret
relativt_form_utm_cookie → 'always'. Klick-id (gclid, fbclid) kräver nu
samtycke till marknadsföring; statistik räcker för UTM, landningssida och
hänvisare. Nytt: stöd för WP Consent API, en JS-krok för egna
samtyckeslösningar och filtrerbara samtyckeskategorier.

= 1.6.1 =
Statistiksidan: listor där inte alla inskick har ett värde – hänvisande
webbplatser, UTM-taggar, annonsklick, sidor och följda fält – får en grå
sista rad med resten, t.ex. "Ingen extern webbplats", så att andelarna går
jämnt upp i 100 %.

= 1.6.0 =
Nytt fältval "Visa i statistiken" för rullistor, val-knappar, radioknappar,
flerval, kryssrutor och dolda fält. Följda fält får ett eget kort under
Formulär → Statistik med fördelningen av svaren. Fritext kan aldrig följas.
Av som standard – ingenting ändras förrän valet slås på.

= 1.5.2 =
Statistiksidan: inskick som bara har ett annonsklick-id (gclid från Google
Ads, fbclid från Facebook/Instagram) men inga UTM-taggar redovisas nu för
sig, i ett nytt kort Annonsklick. UTM-korten förklarar varför de är tomma
när kampanjdatan bara består av klick-id.

= 1.5.1 =
Statistiksidans kod läses bara in i wp-admin, inte vid sidvisningar på
sajten. Ingen ändring i funktion.

= 1.5.0 =
Ny sida Formulär → Statistik: inskick över tid, kanaler (sök, social, annonser,
e-post, AI-assistenter m.fl.), topplistor för kampanjparametrar, hänvisande
webbplatser, landningssidor och sidorna formulären skickades från, samt enhet,
webbläsare och veckodag × klockslag. Räknar på sparade inskick och visar inga
personuppgifter. Ingenting ändras i formulären, mailen eller den data som sparas.

= 1.4.0 =
Headless-stöd: nytt publikt endpoint GET /wp-json/relativt-form/v1/form/<id>
med formulärdefinitionen (fält, texter, meddelanden), så att en frontend kan
rendera formuläret själv och skicka till det befintliga REST-API:et.
Mottagare, avsändare och nycklar följer aldrig med. Nytt valfritt spamskydd:
Cloudflare Turnstile per formulär, nycklar under Standardvärden eller i
wp-config.php. Avstängt som standard – ingenting ändras för sajter som inte
slår på det.

= 1.3.0 =
Nytt fältval: "Visa etikett". Ikryssad som standard; kryssas den ur döljs
etiketten visuellt på sajten men ligger kvar för skärmläsare, så fältet
behåller sitt tillgängliga namn. Befintliga formulär påverkas inte –
etiketten visas som förut tills valet stängs av uttryckligen.

= 1.2.0 =
Ny fälttyp: URL. Valideras och normaliseras (https:// läggs på om schemat
saknas) på samma sätt som e-post och telefon, och renderas som en klickbar
länk i mailet som skickas vid inskick i stället för ren text.

= 1.1.3 =
Rättat: fälttypen Dolt fält skickades aldrig med i inskicket, så värden
satta via shortcode-attribut nådde varken mail, ämnesrad eller inskick.

= 1.1.2 =
Standard-CSS:en städad: ingen !important i utseende-regler, ingen påtvingad
typografi (versaler/letter-spacing), skicka-knappen innehållsbred på desktop
och full bredd först under 768px, kryssrutor centrerade. OBS: syns på sajter
som förlitat sig på de gamla standardvärdena.

= 1.1.1 =
Tack-sida per formulär: omdirigering vid lyckat inskick, gjord som mål
för konverteringsspårning.

= 1.1.0 =
Kampanjkakan respekterar Relativt Cookie Consent, tidsspärren gör om inskicket
tyst i stället för att svälja det, länkspärr mot spam, hjälptext per fält,
varning i wp-admin när mail inte kunnat skickas, CSV-exporten skyddad mot
formelinjektion, tillgänglighetsförbättringar och rättad uppdaterings-URL.

= 1.0.0 =
Första releasen som fristående plugin.
