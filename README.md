# Relativt Formulär

Formulärmotor för WordPress. Bygg formulär i wp-admin, varje formulär får en egen shortcode.

Byggd för byråarbete: samma motor på flera kundsajter, formulär som kan flyttas mellan projekt, och en kund som klarar att ändra i sina egna fält utan att höra av sig.

## Vad den gör

- **Formulärbyggare i wp-admin.** Fält läggs till, döps om och sorteras genom att dra. Varje formulär får en shortcode.
- **Villkorliga fält** som utvärderas *på servern*. Ett fält som inte ska synas renderas dolt direkt i HTML:en — det behöver alltså inte JavaScript för att göra rätt, och en besökare med skript avstängt ser samma formulär som alla andra.
- **Flerstegsformulär** med validering per steg, villkor på hela steg, stegindikator och animationer – av som standard, se [Flerstegsformulär](#flerstegsformulär).
- **Dynamiska alternativ och sidkontext.** Sajtens kod kan fylla alternativen i ett val-fält och spärra enskilda alternativ (t.ex. fullbokade kurstillfällen), och servern validerar mot samma lista. Formuläret kan veta vilken sida det står på – av som standard, se [Alternativ från sajtens kod och sidkontext](#alternativ-från-sajtens-kod-och-sidkontext).
- **Mottagarregler.** Skicka till olika adresser beroende på vad besökaren svarat. Regler får skrivas med antingen etiketten eller det tekniska värdet — båda träffar.
- **Validering** av e-post, telefon och URL, spegelvänd mellan PHP och JavaScript så klienten och servern aldrig är oense. Svenska nummer normaliseras till ett format, internationella släpps igenom. URL:er normaliseras med `https://` om schemat saknas, så länken alltid går att klicka på i mailet. [Bekräftelsefält](#bekräftelsefält) låter besökaren skriva t.ex. e-postadressen två gånger.
- **Spamskydd** utan CAPTCHA: honungsfälla, HMAC-signerad tidsstämpel med minsta tid, frekvensspärr per IP och länkspärr i textrutor. Valfritt per formulär: [Cloudflare Turnstile](#cloudflare-turnstile).
- **UTM-attribution** via förstapartskaka, så att inskicket bär med sig vilken kampanj besökaren kom ifrån. Kakan skrivs bara med samtycke via [Relativt Cookie Consent](https://github.com/relativtwebb/relativt-cookie-consent), WP Consent API eller en egen JS-krok, och annonsklick-id (`gclid`/`fbclid`) bara med samtycke till marknadsföring – se [Kampanjkakan och samtycke](#kampanjkakan-och-samtycke).
- **Inskickslagring** med konfigurerbar gallring och CSV-export.
- **Webhook per formulär:** inskicket som JSON till t.ex. Zapier, efter mailet och efter att besökaren fått sitt svar, med omförsök och status på inskicket – av som standard, se [Webhook](#webhook).
- **Personuppgifter:** inskicken kan exporteras och raderas med WordPress integritetsverktyg, samtyckesrutan sparas med texten som gällde, IP-adressen sparas bara om den slås på – se [Personuppgifter](#personuppgifter).
- **Cookie-samtycket i inskicket:** med [Relativt Cookie Consent](https://github.com/relativtwebb/relativt-cookie-consent) på sajten kan ett formulär spara besökarens val för statistik och marknadsföring med inskicket – av som standard, se [Cookie-samtycket i inskicket](#cookie-samtycket-i-inskicket).
- **Tillgänglighet:** riktiga etiketter, fel kopplade till fälten och upplästa, fokus till första felet, och autofyll-attribut på fält för besökarens egna uppgifter (WCAG 1.3.5) – se [Autofyll](#autofyll).
- **Statistik** över inskickens metadata: över tid, kanaler, kampanjer, sidor, enhet och klockslag – se [Statistik](#statistik).
- **Export och import av formulärdefinitioner** som JSON.
- **Headless.** Formulärdefinitionen finns som publikt REST-endpoint, så en frontend (t.ex. Next.js) kan rendera formuläret själv och skicka till samma API – se [Headless: rendera formuläret själv](#headless-rendera-formuläret-själv).

## Krav

- WordPress 6.0 eller senare
- PHP 8.0 eller senare
- **Advanced Custom Fields Pro** — formulärbyggaren är byggd på repeater-fältet, som bara finns i Pro

Saknas ACF Pro startar motorn ändå, så att posttyper, sparade formulär och inskick förblir åtkomliga, men byggaren visas inte och ett tydligt meddelande förklarar varför.

## Installation

Ladda ner senaste zip-filen under [Releases](../../releases), installera under **Insticksprogram → Lägg till → Ladda upp**, aktivera.

Uppdateringar dyker sedan upp som vanligt under Insticksprogram så fort en ny release taggas här. Bara formulär som är **publicerade** visas för besökare och tar emot inskick; ett utkast visas inte (redaktörer ser en notis i stället).

## Användning

Skapa ett formulär under **Formulär → Skapa nytt**, bygg fälten, publicera. Kopiera shortcoden:

```
[relativt_formular id="123"]
```

### Förvälja ett värde per sida

Alla shortcode-attribut som matchar en fältnyckel blir förvalt värde. Ligger samma formulär på två sidor kan de alltså börja i olika lägen:

```
[relativt_formular id="123" jag_ar="foretag"]
[relativt_formular id="123" jag_ar="kandidat"]
```

Villkorliga fält rättar sig efter förvalet redan vid renderingen.

Shortcoden tar också ett `class`-attribut som lägger egna klasser på formulärets rot – se [Olika utseende per formulär](#olika-utseende-per-formulär).

### Autofyll

Fält för besökarens egna uppgifter får ett `autocomplete`-attribut, så att webbläsaren kan fylla i dem och hjälpmedel vet vad de gäller (WCAG 1.3.5, nivå AA). Valet **Autofyll** finns för fälttyperna text, e-post, telefon och URL:

- **Automatiskt** (standard). E-post, telefon och URL efter typen. Textfält efter nyckeln: `namn` → `name`, `fornamn`/`efternamn` → `given-name`/`family-name`, `foretag` → `organization`, `titel` → `organization-title`, `adress`, `postnummer`, `ort` och `land`. Okända fält får inget attribut – hellre inget än en gissning som fyller i fel uppgift. Befintliga formulär med sådana fält klarar sig alltså utan att någon öppnar dem.
- **Ett uttryckligt värde** (Namn, Förnamn, Företag/organisation …) när fältet heter något annat.
- **Inget** för fält som inte är en uppgift om besökaren, t.ex. *Namn på er kontaktperson hos oss*.

### Telefonfält med landsväljare

Fälttypen Telefon har valet **Landsväljare** (av som standard). På: en rullista med flagga och landsnummer framför numret, och numret förifyllt med landsnumret. **Förvalt land** väljs per fält. Av: ett vanligt telefonfält, precis som förut.

- Byter besökaren land byts landsnumret och numret behålls. Skriver besökaren ett annat landsnummer följer rullistan med.
- Fältet skickas som ett vanligt värde (`+46701234567`), nollan före abonnentnumret tas bort (Italien undantaget), och bara landsnumret kvar räknas som tomt. Servern validerar som vanligt och sparar svenska nummer som `0701234567`.
- Länderna (Norden först, sedan resten av Europa och några till) kan ändras med filtret `relativt_form_phone_countries`, standardlandet med `relativt_form_phone_default_country`.
- Windows ritar flaggemojis som bokstäver (`SE`); väljaren fungerar ändå.

### Bekräftelsefält

Fälttypen **Bekräftelse (upprepa fält)** låter besökaren skriva en uppgift två gånger, t.ex. *E-post* och *Bekräfta e-post*. Välj fältet i **Ska stämma med**; går fältet inte att välja är det nytt – spara formuläret först.

- Bekräftelsen **får sin typ från originalet**: e-post, telefon (med landsväljare om originalet har en), URL, nummer, datum eller text, med samma tangentbord på mobilen och samma autofyll. Textrutor och valfält kan inte bekräftas.
- Den är **obligatorisk när originalet är det**, och ärver originalets villkor om den saknar ett eget. Är originalet dolt kontrolleras ingen av dem. Etikett, platshållare, hjälptext och bredd är bekräftelsens egna; förvalt värde och förval från shortcode eller URL fylls aldrig i.
- **Jämförelsen:** mellanrum i kanterna räknas inte och flera mellanrum i rad räknas som ett. E-post jämförs utan skillnad på versaler, telefonnummer och webbadresser i normaliserad form (`070-123 45 67` = `+46 70 123 45 67`, `exempel.se` = `https://exempel.se`). Text, nummer och datum jämförs exakt. Samma regler i PHP och JS.
- **Felen:** stämmer värdena inte visas `Stämmer inte överens. Kontrollera att du skrivit likadant båda gångerna.` vid bekräftelsen (meddelandenyckeln `confirm` i `relativt_form_messages`). Tom bekräftelse av ett ifyllt original ger *Fyll i detta fält.* Har originalet ett eget fel säger bekräftelsen ingenting.
- Bekräftelsen **sparas aldrig**: den finns inte i mailet, i inskicket, i CSV-exporten eller i statistiken, och kan inte användas i villkor eller mottagarregler.
- Pekar fältet inte på något giltigt (originalet borttaget) ritas det inte ut. Fältkartan i sidokolumnen säger då *saknar fält att stämma med*.

### Ikon i knappen

Under formulärets flik **Texter** väljer du **Ikon i knappen** i ett rutnät med ikoner. **Ingen ikon** ger en knapp med bara text. Urvalet är 39 vanliga ikoner ur [Lucide](https://lucide.dev) – pilar åt båda hållen, skicka, brev, bock, telefon, kalender, ladda ner, varukorg m.fl. – inbyggda i pluginet, så sidan hämtar inget från tredje part.

- **Standard (pil)** är förvalet och är exakt den pil knappen alltid haft. Formulär som aldrig fått ett val ser alltså likadana ut efter uppdateringen.
- Valet sparas som en nyckel (t.ex. `send`), aldrig som SVG-kod. Det följer med i JSON-exporten och en importfil kan inte smuggla in markup. En nyckel som inte finns längre (gammal export) ger standardpilen.
- Ikonerna är linjer i knappens textfärg. Storleken styrs av `--xf-icon-size` och linjetjockleken av `--xf-icon-stroke` (standard `2`, Lucides eget). Standardpilen är en fylld form och påverkas inte av tjockleken.
- Behövs en ikon som inte finns i urvalet: filtret `relativt_form_submit_icon` byter ut SVG:t i kod, se [Filter](#filter). Filtret får det valda SVG:t som utgångsvärde och ikonens nyckel som tredje argument.
- Lägga till en ikon i urvalet: kopiera elementen ur SVG-filen på lucide.dev och lägg en rad i `ICONS` i `includes/class-relativt-form-icons.php`. Väljaren, renderingen och testerna läser alla därifrån. Lucides licens (ISC, och MIT för de ikoner som kommer från Feather) ligger i `includes/LUCIDE-LICENSE.txt` och följer med i zip-filen.

### Flerstegsformulär

Dela formuläret i steg med **Nästa** och **Tillbaka**: lägg rader av typen **Nytt steg (flerstegsformulär)** i fältlistan där varje nytt steg ska börja, och slå på **Flerstegsformulär** under **Inställningar → Steg**. Av som standard. Formulär som inte slås på är byte för byte oförändrade.

- Varje steg kontrolleras innan besökaren får gå vidare. Tillbaka kontrollerar ingenting. Allt skickas som **ett** inskick i sista steget.
- Ett villkor på en stegrad hoppar över hela steget. Överhoppade steg räknas inte i indikatorn och deras fält skickas inte med, inte heller på servern.
- Stegindikator (stapel och text, bara text eller ingen), animation (glid, tona eller ingen, styrd av `--xf-step-duration` m.fl.), knapptexter och ikoner på Nästa och Tillbaka väljs per formulär.
- Eventet `relativt-form:step` sänds vid varje stegbyte, för spårning av var besökare hoppar av.

Hela genomgången – villkor, validering, egna CSS- och JS-animationer, spårning, styling, headless och begränsningar – finns i **[docs/flerstegsformular.md](docs/flerstegsformular.md)**.

### Flerspråkiga sajter

Modellen är **ett formulär per språk**: exportera formuläret som JSON, importera det på samma sajt, översätt kopian och lägg dess shortcode på sidan i rätt språk. Formulärets egna texter – etiketter, knappar, tackruta, felmeddelande och tack-sidans URL – skrivs då på formulärets språk.

Texterna som inte hör till något formulär (felmeddelanden, stegräknaren, fallbacks som *Skicka* och sajtens standardvärden) översätts i **Polylang** under Språk → Översättningar, gruppen *Relativt Formulär*, eller med filtret `relativt_form_messages` som får språket som andra argument. Sidans språk följer med REST-anropen, så fel från servern kommer på samma språk som sidan. Utan Polylang och med ett enda språk ändras ingenting.

Hela genomgången finns i **[docs/flersprakiga-sajter.md](docs/flersprakiga-sajter.md)**.

### Alternativ från sajtens kod och sidkontext

**Koppla inskicket till sidan** under **Inställningar → Lagring** (av som standard) gör att formuläret vet vilken publik post det står på. Post-ID:t följer med inskicket i ett dolt, signerat fält, och sidtitel och post-ID hamnar i mailet, inskicket och CSV-exporten. Sajtens kod får post-ID:t i `$body['post_id']` i `relativt_form_errors`, till exempel för att stoppa anmälningar efter ett events starttid.

Filtret `relativt_form_field_choices` låter sajtens kod fylla alternativen i en rullista, radioknappar, val-knappar eller flerval – per sida, utifrån `$context['post_id']` – och spärra enskilda alternativ med `'disabled' => true`. Ett spärrat alternativ syns men går inte att välja. Servern validerar mot samma lista, som den ser ut vid inskicket: ett alternativ som spärrats sedan sidan cachades avvisas med `choice_disabled` vid fältet.

```php
add_filter( 'relativt_form_field_choices', function ( $list, $field, $form_id, $context ) {
	if ( 'tillfalle' !== $field['key'] ) {
		return $list;
	}
	return min_sajt_tillfallen( (int) $context['post_id'] ); // [ [ 'value' => …, 'label' => …, 'disabled' => bool ], … ]
}, 10, 4 );
```

Hela genomgången, med ett komplett exempel som läser en ACF-repeater och tömmer LiteSpeed-cachen, finns i **[docs/dynamiska-alternativ.md](docs/dynamiska-alternativ.md)**.

### Webhook

Under formulärets flik **Webhook** (av som standard) skickas varje inskick som JSON till en `https`-adress, t.ex. en Zapier-zap: fältnycklar med tekniska värden (`fields`) och visningsvärden (`fields_display`), formulär, inskickets id, tidpunkt och metadata (sida, sidtitel och post-ID, kampanjdata). Ett valfritt eget huvud bär en delad hemlighet, och **Skicka testinskick** skickar exempeldata med formulärets riktiga fältnycklar.

Ordningen är spara → mejl → webhook. Anropet görs efter att besökaren fått sitt svar, och ett fel där stoppar aldrig mejlet. Misslyckas det görs ett omförsök efter fem minuter via WP-Cron. Status, svarskod och antal försök sparas på inskicket och syns i inskickslistan, och inskicket kan skickas om för hand. Filtren `relativt_form_webhook_payload` och `relativt_form_webhook_args` lägger till egna nycklar och huvuden.

Hela genomgången – dataformatet, WP-Cron och cron-jobb, säkerhet, flytt mellan miljöer och ett komplett exempel för Zapier – finns i **[docs/webhook.md](docs/webhook.md)**.

### Tack-sida i stället för tack-rutan

Fyll i **Tack-sida (URL)** under formulärets flik Texter – t.ex. `/tack/` – så skickas besökaren dit efter lyckat inskick, i stället för att tack-rutan visas. Under **Formulär → Standardvärden** kan en gemensam tack-sida sättas för hela sajten; formulärets eget värde vinner alltid.

Det här är rätt upplägg för konverteringsspårning: gör tack-sidan till mål i GA4 eller Google Ads, så behövs ingen event-koppling alls. Eventet `relativt-form:success` sänds visserligen även vid omdirigering (se [Event](#event)), men en event-baserad spårning hinner sällan iväg innan sidbytet – på sajter med tack-sida hör spårningen hemma på själva tack-sidan.

## Styla formuläret

Motorn levererar neutral markup, och pluginets CSS är ett golv – inte ett tak. Ingen utseende-regel använder `!important` och inga typografiska tyckanden (versaler, letter-spacing) ligger i vägen: formuläret ärver sajtens typografi, och sajtens CSS vinner med vanlig specificitet. De enda `!important` som finns är funktionsregler som aldrig ska stylas – honungsfällans döljning, villkorsdolda fält och builder-läget.

Det finns tre nivåer, från minst till mest arbete. Gemensamt för alla: **redigera aldrig pluginets egna filer.** De skrivs över vid varje uppdatering, så en färg som ändrats direkt i `assets/css/relativt-formular.css` försvinner nästa gång en release rullas ut.

### Nivå 1: skriv över variablerna (räcker nästan alltid)

Allt utseende – färger, luft, rundning, storlekar – styrs av CSS-variabler på `.relativt-form`. Skriv över dem från sajtens egen CSS (Oxygens stylesheet, child-temat, eller **Utseende → Anpassa → Ytterligare CSS**). Den dubblade klassen gör att sajtens värden alltid vinner över pluginets standard, oavsett i vilken ordning filerna råkar laddas:

```css
.relativt-form.relativt-form {
	--xf-accent: #0a3d62;        /* knappens bakgrund */
	--xf-accent-text: #ffffff;   /* knappens text och ikon */
	--xf-field-bg: #f0f4f8;      /* fältens bakgrund */
	--xf-radius: 8px;            /* rundning på fält och knapp */
}
```

Typsnittet behöver aldrig sättas – formuläret ärver alltid sajtens (`font-family: inherit` rakt igenom).

| Variabel | Standard | Styr |
|---|---|---|
| `--xf-gap` | `20px` | avstånd mellan kolumner, val-knappar |
| `--xf-gap-row` | `22px` | avstånd mellan rader |
| `--xf-radius` | `2px` | rundning på fält och knapp |
| `--xf-field-bg` | `#f5f5f4` | fältens bakgrund |
| `--xf-field-bg-focus` | `#efeeec` | fältens bakgrund vid hover/fokus |
| `--xf-field-pad-y` / `--xf-field-pad-x` | `16px` / `18px` | fältens inre luft |
| `--xf-text` | `#2b2a28` | text i fälten |
| `--xf-placeholder` | `#b6b4b0` | platshållartext |
| `--xf-label` | `#2b2a28` | etiketternas färg |
| `--xf-label-size` | `13px` | etiketternas storlek |
| `--xf-input-size` | `16px` | textstorlek i fälten och på knappen |
| `--xf-active-bg` / `--xf-active-text` | `#2b2a28` / `#fff` | vald val-knapp |
| `--xf-accent` / `--xf-accent-text` | `#2b2a28` / `#fff` | skicka-knappen |
| `--xf-icon-size` | `22px` | ikonen i knappen |
| `--xf-icon-stroke` | `2` | linjetjocklek för ikoner ur Lucide (standardpilen är fylld och påverkas inte) |
| `--xf-phone-divider` | `#d8d6d2` | linjen mellan landsväljaren och numret i telefonfält |
| `--xf-disabled-opacity` | `0.45` | spärrade alternativ (1.16.0); variabeln sätts inte i `:root`, standardvärdet ligger i regeln |
| `--xf-error` | `#b32d2e` | felmeddelanden |
| `--xf-focus-ring` | `#2b2a28` | fokusram |

Typografin är medvetet neutral – ingen `text-transform`, ingen `letter-spacing`. Vill sajten ha versala etiketter läggs det till på samma sätt: `.relativt-form.relativt-form .xf-label { text-transform: uppercase; letter-spacing: .08em; }`. Skicka-knappen är innehållsbred på desktop och full bredd under 768px; ska den alltid vara full bredd: `.relativt-form.relativt-form .xf-submit { width: 100%; }`. Brytpunkten (768px) är däremot ingen variabel – CSS kan inte läsa variabler i media-frågor.

### Olika utseende per formulär

Grunden sätts en gång; en variant skriver bara över de variabler som skiljer. Tre sätt att peka ut vilket formulär som avviker:

**Per formulär, via id.** Roten bär alltid formulärets id som `data-xf-form`, så ett enskilt formulär kan stylas utan något förarbete:

```css
.relativt-form[data-xf-form="123"] { --xf-accent: #7a1f1f; }
```

**Per placering eller som namngiven variant, via shortcoden.** `class`-attributet lägger egna klasser på roten – samma formulär kan se olika ut på två sidor, och varianten följer med om formuläret exporteras till en annan sajt (till skillnad från id:t, som blir nytt vid import):

```
[relativt_formular id="123" class="form--mork"]
```

```css
.relativt-form.form--mork {
	--xf-field-bg: #2b2a28;
	--xf-text: #ffffff;
	--xf-placeholder: #8b8985;
}
```

**Per formulär, i knappfiltren.** Filtren får formulärets id som andra argument:

```php
add_filter( 'relativt_form_submit_class', fn( $c, $form_id ) =>
	123 === $form_id ? trim( "$c btn-secondary" ) : $c, 10, 2 );
```

### Nivå 2: låt knappen ärva temats utseende

På en sidbyggarsajt vill man ofta att skicka-knappen ska se ut och animeras exakt som temats övriga knappar. Skjut in temats klasser via filtren (exempel under [Filter](#filter) nedan). Krockar pluginets egen knappstyling med temats – t.ex. paddingen eller bakgrunden – skrivs den över från sajtens CSS med dubblad klass, i stället för att röra pluginfilen:

```css
.relativt-form .xf-submit.xf-submit { padding: 14px 24px; background: none; }
```

### Nivå 3: stäng av pluginets CSS och styla allt själv

```php
add_filter( 'relativt_form_enqueue_css', '__return_false' );
```

Då levererar pluginet bara markup, och sajten stylar mot klasserna: `.xf-grid`, `.xf-field` (`--full`/`--half`/`--third`), `.xf-label`, `.xf-input`, `.xf-textarea`, `.xf-select`, `.xf-buttons` med `.xf-choice-label`, `.xf-radios`, `.xf-checks`/`.xf-check`, `.xf-help`, `.xf-error`, `.xf-form-error`, `.xf-actions`/`.xf-submit`, `.xf-consent`, `.xf-thanks`.

**Tre saker MÅSTE sajtens CSS då ta ansvar för**, eftersom de annars låg i stilmallen som stängdes av:

1. **Honungsfällan.** `.xf-hp` måste flyttas ut ur synfältet (position absolut utanför skärmen – inte `display: none`, en del bottar hoppar över helt dolda fält). Syns den fyller riktiga besökare i den, och deras inskick tystas som spam.
2. **Villkorsdolda fält.** Sätter sajten `display` på `.xf-field` slår det ut webbläsarens inbyggda döljning av `[hidden]` – lägg till `.xf-field[hidden] { display: none !important; }`, annars syns fält som villkoren skulle dölja.
3. **Tack-rutan och formuläret.** Samma sak där: `.xf-form[hidden], .xf-thanks[hidden] { display: none !important; }`.

## Filter

Motorn levererar neutral markup som fungerar i vilket tema som helst. Vill sajten att knappen ska ärva sitt eget utseende skjuter den in sina klasser:

```php
// Oxygen: temats knappanimation letar efter just de här klasserna.
add_filter( 'relativt_form_submit_class',      fn( $c ) => trim( "$c btn" ) );
add_filter( 'relativt_form_submit_text_class', fn( $c ) => trim( "$c ct-text-block" ) );
add_filter( 'relativt_form_submit_icon_class', fn( $c ) => trim( "$c ct-fancy-icon" ) );
```

| Filter | Standard | Gör |
|---|---|---|
| `relativt_form_enqueue_css` | `true` | Sätt `false` om sajten stylar formuläret själv |
| `relativt_form_always_enqueue` | `true` | Sätt `false` för att bara ladda på sidor som faktiskt renderar shortcoden |
| `relativt_form_submit_class` | `''` | Extra klasser på knappen |
| `relativt_form_submit_text_class` | `''` | Extra klasser på knapptexten |
| `relativt_form_submit_icon_class` | `''` | Extra klasser på ikonen |
| `relativt_form_submit_icon` | ikonen som valts i formuläret | Byt ikonens SVG, eller returnera `''` för ingen ikon. Får `$svg`, `$form_id` och `$icon_key`. Vinner över valet i byggaren |
| `relativt_form_messages` | svenska texter, översatta av Polylang om det finns | Byt besökartexterna (felmeddelanden m.m.). Samma lista driver PHP och JS. Får sedan 1.15.0 även `$lang` (Polylangs språkkod eller WordPress locale) och `$form_id` (`0` för sidans gemensamma texter); registrera med `10, 3` för att ta emot dem. Körs efter Polylang och vinner alltid |
| `relativt_form_phone_countries` | inbyggd lista | Länderna i landsväljaren: `ISO => [ 'name' => …, 'dial' => … ]`. Ordningen styr rullistan |
| `relativt_form_phone_default_country` | `'SE'` | Standardland för landsväljare utan eget val. Får `$field` |
| `relativt_form_max_links` | `3` | Max antal länkar i en textruta innan inskicket avvisas. `0` stänger av |
| `relativt_form_utm_cookie` | `'auto'` | Kampanjkakans samtyckesläge: `auto`, `always` eller `never` |
| `relativt_form_consent_categories` | `attribution`: statistics, marketing · `click_ids`: marketing | Samtyckeskategorierna för kampanjkakans två delar, se [Kampanjkakan och samtycke](#kampanjkakan-och-samtycke) |
| `relativt_form_privacy_erase` | `true` | Sätt `false` för ett inskick som inte får raderas via integritetsverktyget (får inskickets id), se [Personuppgifter](#personuppgifter) |
| `relativt_form_client_ip` | `REMOTE_ADDR` | Peka ut besökarens riktiga IP bakom proxy/CDN |
| `relativt_form_stats_channel` | inbyggd klassning | Klassa om ett inskicks kanal på statistiksidan, se [Statistik](#statistik) |
| `relativt_form_step_button_class` | Nästa: som `relativt_form_submit_class`, Tillbaka: `''` | Klasser på Nästa/Tillbaka i flerstegsformulär. Får `$form_id` och `$dir` (`next`/`prev`). Även `_text_class` och `_icon_class`, se [docs/flerstegsformular.md](docs/flerstegsformular.md) |
| `relativt_form_step_icon` | ikonen som valts i formuläret | Byt Nästa/Tillbaka-ikonens SVG. Får `$svg`, `$form_id`, `$dir`, `$icon_key` |
| `relativt_form_step_counter` | `'Steg {current} av {total}'` | Texten i stegindikatorn |
| `relativt_form_webhook_payload` | datan enligt [docs/webhook.md](docs/webhook.md) | Ändra eller lägg till nycklar i webhookens JSON. Får `$data`, `$form_id`, `$values`, `$meta`; returnera `null` för att inte skicka |
| `relativt_form_webhook_args` | timeout 10, inga omdirigeringar, JSON-huvuden | Argumenten till `wp_safe_remote_post()`. Får `$args`, `$form_id`, `$data`. Timeouten hålls inom 1–10 sekunder |
| `relativt_form_store_cookie_consent` | `true`, utom för inskick från en annan domän | Spara besökarens cookie-samtycke med inskicket. Får `$store` och `$form_id`; registrera med `10, 2`. Körs bara när formulärets inställning är på och Relativt Cookie Consent finns, se [Cookie-samtycket i inskicket](#cookie-samtycket-i-inskicket) |
| `relativt_form_field_choices` | alternativen ur fältets textruta | Fyll eller spärra alternativen i val-fält. Får `$list`, `$field`, `$form_id` och `$context` (`post_id`, `phase`); registrera med `10, 4`. Se [docs/dynamiska-alternativ.md](docs/dynamiska-alternativ.md) |

### Krokar för tillägg (1.9.0)

För tillägg som bygger på motorn, t.ex. ett beställningsformulär som skickar med en varukorg. Utan lyssnare ändras ingenting.

| Krok | Typ | Gör |
|---|---|---|
| `relativt-form:payload` | JS-event på formulärets rot | Lägg egen data i `e.detail.payload.extra` före inskicket |
| `relativt_form_errors` | filter (`$errors`, `$form_id`, `$body`) | Egna valideringsfel. En nyckel som inte är ett fält visas under formuläret |
| `relativt_form_values` | filter (`$values`, `$form_id`, `$body`) | Lägg till rader (`key`, `label`, `type`, `raw`, `value`) som följer med i mail, inskick och export |
| `relativt_form_mail_body` | filter (`$html`, `$form_id`, `$values`, `$meta`) | Ersätt eller bygg på mailets HTML |
| `relativt_form_submitted` | åtgärd (`$form_id`, `$values`, `$meta`, `$entry_id`, `$sent`) | Efter ett lyckat inskick |

`extra` kommer från besökarens webbläsare: tvätta och kontrollera allt i den på servern. Motorn själv läser aldrig `extra`.

`e.detail.formId` är en sträng (som i `relativt-form:success`), så jämför med `'42'`, inte `42`. Bygg vidare på `extra` i stället för att ersätta det, så att flera tillägg kan dela formulär.

```js
document.addEventListener('relativt-form:payload', (e) => {
  if (e.detail.formId !== '42') return;
  e.detail.payload.extra = { ...e.detail.payload.extra, varukorg: hamtaVarukorg() };
});
```

Rader från `relativt_form_values` ligger i samma lista som formulärets egna fält. `value` och `raw` ska vara strängar. Ge raderna en egen nyckel, t.ex. med tilläggets namn som prefix: en rad som skriver över ett befintligt fält påverkar också mottagarreglerna, `{nyckel}` i ämnesraden, Svara-till (första `email`-raden) och statistiken för följda fält.

```php
add_filter( 'relativt_form_errors', function ( $errors, $form_id, $body ) {
	if ( 42 === $form_id && empty( $body['extra']['varukorg'] ) ) {
		$errors['varukorg'] = 'Varukorgen är tom.';
	}
	return $errors;
}, 10, 3 );
```

**Om `relativt_form_client_ip`:** bakom Cloudflare eller annan proxy är `REMOTE_ADDR` proxyns adress – då delar alla besökare samma frekvensspärr (fem inskick per tio minuter för hela sajten) och IP-loggen blir meningslös. På en Cloudflare-sajt:

```php
add_filter( 'relativt_form_client_ip', fn( $ip ) => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip );
```

Filtrera aldrig in `X-Forwarded-For` rakt av på en sajt utan betrodd proxy – den headern kan vem som helst skicka, och då väljer spammaren sin egen frekvensspärr.

**Om `relativt_form_messages`:** för en engelskspråkig kundsajt räcker det att byta texterna – inga språkfiler:

```php
add_filter( 'relativt_form_messages', fn( $m ) => array_merge( $m, [
	'required' => 'This field is required.',
	'email'    => 'Please check the email address.',
] ) );
```

På en flerspråkig sajt utan Polylang väljer filtret text efter språket (1.15.0). Ett filter med ett argument, som det ovan, fungerar oförändrat:

```php
add_filter( 'relativt_form_messages', function ( array $m, string $lang, int $form_id ): array {
	return 0 === strpos( $lang, 'en' ) ? array_merge( $m, [ 'required' => 'This field is required.' ] ) : $m;
}, 10, 3 );
```

Se [docs/flersprakiga-sajter.md](docs/flersprakiga-sajter.md).

**Om `always_enqueue`:** standard är att ladda överallt. Renderas formuläret i en modal som byggs i sidfoten — vilket är fallet i de flesta sidbyggare — hinner en villkorlig laddning inte med, och stilmallen skulle hamna efter sidan ritats. Vet sajten att formuläret bara finns i innehållet går det att stänga av.

## Statistik

**Formulär → Statistik** sammanställer metadatan som redan sparas med varje inskick. Ingenting nytt samlas in, och sidan kräver samma behörighet som inskickslistan (`edit_pages`).

Välj period (7, 30 eller 90 dagar, 12 månader, i år, alla sparade inskick eller eget intervall) och ett eller alla formulär. Sidan visar:

- **Nyckeltal:** antal inskick jämfört med föregående period (”I år” jämförs med samma datum i fjol), snitt per vecka, andel med kampanjdata och misslyckade notismail med länk till inskicken.
- **Inskick över tid** per dag, vecka eller månad beroende på periodens längd, med verktygstips per stapel och tabellvy. En vecka eller månad som perioden bara delvis täcker säger det.
- **Kanaler, per formulär, enhet och webbläsare.**
- **Kampanjer:** topplistor för `utm_source`, `utm_medium` och `utm_campaign` (versaler slås ihop), plus **Annonsklick** för inskick med `gclid` (Google Ads automatiska taggning) eller `fbclid` (alla länkar från Facebook och Instagram, även vanliga inlägg). Ett inskick kan ha klick-id utan en enda UTM-tagg, och då räknas det i andelen med kampanjdata men syns bara i Annonsklick.
- **Sidor:** hänvisande webbplatser, landningssidor och sidorna formuläret skickades från – sökväg utan frågesträng.

Andelarna räknas alltid på alla inskick i perioden. Listor där inte alla inskick har ett värde – hänvisare, UTM-taggar, annonsklick, sidor och följda fält – avslutas med en grå restrad (*Ingen extern webbplats*, *Utan utm_source*, *Ej besvarat* …), så att varje kort går jämnt upp i 100 %.
- **Veckodag × klockslag** i sajtens tidszon.
- **Formulärsvar** för fält som följs – se nedan.

### Följa fält i statistiken

Slå på **Visa i statistiken** på ett fält i formulärbyggaren, så får fältet ett eget kort under *Formulärsvar* med fördelningen av svaren – t.ex. hur stor andel som valt *Företag* respektive *Privatperson* i ett "Jag är"-fält.

- Går bara att slå på för **rullista, val-knappar, radioknappar, flerval, kryssruta och dolda fält**. Fritext – namn, e-post, telefon, textrutor – kan aldrig följas, så inga personuppgifter hamnar i statistiken.
- Val räknas på det tekniska värdet och visas med den etikett valet har *nu*. Byter du en etikett slås gamla och nya inskick ihop. Ett val som tagits bort visas med etiketten det hade när inskicket kom in.
- **Ej besvarat** (grå stapel) är inskick där fältet lämnades tomt eller var dolt av ett villkor. Andelarna räknas på alla inskick från formuläret under perioden.
- Flerval kan ge mer än 100 % tillsammans, eftersom ett inskick kan ha flera val.
- Med *Alla formulär* valt får varje kort formulärets namn i rubriken.
- Valet följer med när formuläret exporteras och importeras, men aldrig i det publika headless-endpointet.
- Gäller även inskick som kom in innan valet slogs på, så länge de inte har gallrats.


### Så räknas kanalen

Kampanjparametrar vinner över hänvisande sida, och en uttrycklig annonsmarkering vinner över allt:

| Kanal | När |
|---|---|
| Betald social | `utm_medium` med t.ex. `cpc`, `paid`, `paid_social`, `display` **och** social källa (`linkedin`, `facebook`, `fbclid` …) |
| Betald sök | `gclid`, eller annonsmedium med sökmotor som källa eller `cpc`/`ppc`/`search` i mediet |
| Övriga annonser | Annonsmedium i övrigt (t.ex. `display` från ett annonsnätverk) |
| AI-assistenter | Hänvisning eller `utm_source` från ChatGPT, Perplexity, Claude, Gemini, Copilot m.fl. |
| E-post | `utm_medium` `email`/`newsletter`/`nyhetsbrev`, källa som Mailchimp, eller webbmail som hänvisare |
| Social | `utm_medium` `social`, social källa, `fbclid` utan annonsmedium, eller hänvisning från sociala plattformar |
| Organisk sök | `utm_medium=organic` eller hänvisning från sökmotor |
| Övriga kampanjer | Andra UTM-taggar (t.ex. `qr` / `print`) |
| Hänvisning | Annan extern webbplats |
| Direkt / okänd | Ingen kampanj och ingen extern hänvisare |

Egna utm-konventioner klassas om med filtret – kanalnyckeln måste vara en av de ovan (`paid_search`, `paid_social`, `paid_other`, `search`, `social`, `ai`, `email`, `campaign`, `referral`, `direct`):

```php
add_filter( 'relativt_form_stats_channel', function ( $channel, $meta ) {
	return 'kundbrev' === ( $meta['utm']['utm_source'] ?? '' ) ? 'email' : $channel;
}, 10, 2 );
```

### Vad siffrorna inte täcker

- **Bara sparade inskick.** Formulär med *Spara inskick* avslaget räknas inte, och gallrade inskick är borta. Sidan pekar ut båda fallen för den valda perioden.
- **Samtycke.** Utan godkänd kampanjkaka lever attributionen bara på sidan besökaren landade på. Klickar besökaren vidare innan formuläret skickas blir källan *Direkt / okänd*. Klick-id (`gclid`/`fbclid`) sparas bara med samtycke till marknadsföring, så Annonsklick och kanalerna för betald trafik kan visa färre inskick än annonsplattformen när besökaren bara godkänt statistik.
- **iPad** med iPadOS utger sig för att vara en Mac och räknas som dator.

Sammanställningen cachas i sex timmar, men ett nytt eller raderat inskick bryter cachen direkt. Inskicken läses i batcher om 500 med bara de metanycklar sidan behöver, så minnet växer inte med historiken. Fältvärdena läses bara när något fält följs, och reduceras direkt till de följda fälten – namn, e-post och fritext läses aldrig. Eget intervall hålls mellan år 2000 och i dag, högst tio år.

## Kampanjkakan och samtycke

Attributionen sparas i förstapartskakan **`xf_src`** (90 dagar från när kampanjen fångades): UTM-parametrar, landningssida, hänvisande sida och – med samtycke till marknadsföring – `gclid`/`fbclid`. Den är inte nödvändig för att formuläret ska fungera, så den lyder under samtyckesreglerna – ta med den i sajtens cookie-policy.

### Kakans två delar

| Del | Innehåll | Kräver samtycke till (standard) |
|---|---|---|
| `attribution` | `utm_*`, landningssida, hänvisande sida | statistik **eller** marknadsföring |
| `click_ids` | `gclid`, `fbclid` | marknadsföring |

Klick-id är annonsplattformarnas egna identifierare för ett enskilt klick, därför kräver de mer. Saknas samtycket till en del:

- värden från **den här sidans** URL hålls i minnet och följer inte med till nästa sida. UTM-parametrar, landningssida och hänvisare följer med ett inskick från landningssidan. **Klick-id följer bara med inskicket om samtycket till dem finns när det skickas** – i inskicket kopplas de till namn och e-postadress, och sparas sedan i databasen och i mailet;
- delen tas bort ur en befintlig kaka, och läses inte heller ur den;
- ändras samtycket på sidan (även nedgradering från marknadsföring till bara statistik) skrivs kakan om direkt, med oförändrad livslängd. Avskalade värden kommer inte tillbaka om samtycket ges igen.

Kategorierna styrs med filtret `relativt_form_consent_categories`. Någon kategori i listan räcker; en del som saknas behåller standardvärdet, och en tom lista betyder att delen aldrig sparas:

```php
// Attributionen räknas som marknadsföring på den här sajten.
add_filter( 'relativt_form_consent_categories', fn( $c ) => array_merge( $c, [
	'attribution' => [ 'marketing' ],
] ) );
```

Kategorinamnen är de som Relativt Cookie Consent och WP Consent API delar: `statistics`, `statistics-anonymous`, `marketing`, `preferences`, `functional`.

### Samtyckesverktyg

I läget `auto` läses samtycket från det första som finns, i den här ordningen:

1. **[Relativt Cookie Consent](https://github.com/relativtwebb/relativt-cookie-consent).** Samtycket läses med `window.rcc.getConsent()`, som bortser från ett samtycke med äldre samtyckesversion än sajtens, och motorn lyssnar på `rcc_consent_updated` (och `rcc_ready`, om cookie-pluginets skript körs efter formulärets). Har cookie-pluginets skript inte körts alls när sidan laddat färdigt – fördröjt av ett optimeringsplugin, till exempel – läses samtyckeskakan direkt, men bara om dess version stämmer med sajtens samtyckesversion.
2. **[WP Consent API](https://wordpress.org/plugins/wp-consent-api/).** Samtycket läses med `wp_has_consent()` och följs via `wp_listen_for_consent_change`. Kakan registreras med `wp_add_cookie_info()`, så samtyckesverktyg som bygger cookie-deklarationen därifrån listar den. API:et räknas bara när ett samtyckesverktyg satt en samtyckestyp (`optin`/`optout`) – utan typ svarar `wp_has_consent()` ja på allt, och det svaret används inte.
3. **JS-kroken**, för egna samtyckeslösningar:

   ```js
   // Svara true/false per kategori. Får definieras före eller efter formulärskriptet.
   window.relativtFormConsent = (category) => minCmp.harSamtycke(category);

   // När samtycket ändras. detail är valfri och kan bära beskedet direkt.
   document.dispatchEvent(new CustomEvent('relativt-form:consent', { detail: { statistics: true, marketing: false } }));
   ```

   `true`, `'allow'` och `'granted'` räknas som ja; allt annat, och en krok som kastar fel, som nej.

**Finns inget av dem skrivs kakan inte** – attributionen hålls bara i minnet på landningssidan, och en befintlig `xf_src` tas bort. (Före 1.7.0 skrevs kakan direkt i det läget.)

Innan samtycket är avgjort lämnas kakan orörd. WP Consent API:s skript körs efter formulärskriptet, och en JS-krok kan definieras i ett senare skript, så "inget samtyckesverktyg" avgörs först när sidan laddat färdigt.

Felsök en integration i webbläsarens konsol:

```js
relativtForm.consent();
// { mode: 'auto', tool: 'wp-consent-api', attribution: true, clickIds: false }
```

### Läget

Filtret `relativt_form_utm_cookie`:

- **`auto`** (standard). Som ovan.
- **`always`.** Skriv alltid, med klick-id – beteendet utan samtyckesverktyg före 1.7.0. För sajter som hanterar samtycket på annat håll, t.ex. genom att blockera skriptet tills samtycke finns.
- **`never`.** Skriv aldrig. Attributionen lever då bara i minnet, så den följer med inskick från landningssidan men inte mellan sidladdningar.

```php
add_filter( 'relativt_form_utm_cookie', fn() => 'always' );
```

### Cookie-samtycket i inskicket

Sedan 1.18.0. **Av som standard, per formulär:** slå på **Spara besökarens cookie-samtycke** under Inställningar → Lagring. Inställningen visas bara när **Relativt Cookie Consent** är aktivt på sajten. Med den på får varje sparat inskick med sig vad besökaren valt i cookie-rutan när formuläret skickades, för statistik och marknadsföring var för sig:

| Läge | Betyder |
|---|---|
| **Godkänt** | Besökaren har godkänt kategorin. |
| **Nekat** | Besökaren har gjort ett val, men inte godkänt kategorin – t.ex. *Endast nödvändiga*. |
| **Inget val** | Samtyckeskakan `relativt_cookie_consent` saknas, går inte att läsa, eller gäller en äldre samtyckesversion än sajtens. Det sista räknar cookie-pluginet också som inget val: besökaren får rutan igen. |

Samtycket läses på servern ur samtyckeskakan i själva inskicket, med cookie-pluginets `rcc_get_consent()` (1.4.0+) eller, i äldre versioner, med samma regler som formulärets skript. Formulärets skript och sidcache påverkar det inte: `/submit` är ett POST-anrop som inte cachas.

**Var det syns:** i inskicket i wp-admin (egen tabell, *Cookie-samtycke*, under metadatan), som kolumnerna *Cookie-samtycke statistik* och *Cookie-samtycke marknadsföring* allra sist i CSV-exporten, och i integritetsexporten. Det är skilt från **Samtycke**, som är formulärets egen kryssruta.

**Var det inte syns:** i mailet, i webhookens JSON och i `$meta` för `relativt_form_submitted`. Det ligger i ett eget metafält på inskicket, `_xf_cookie_consent` (`[ 'statistics' => 'granted'|'denied'|'none', 'marketing' => … ]`).

**Med inställningen av, eller utan Relativt Cookie Consent,** sparas ingenting, och inskicksvyn, CSV-exporten och integritetsexporten ser ut som förut. Inställningen följer med i JSON-exporten när den är på. Det som visas styrs av inskicken: ett inskick sparat medan cookie-pluginet var aktivt visar sitt samtycke även om cookie-pluginet tas bort senare, och i en CSV med blandade inskick får de utan samtycket tomma celler – skilt från *Inget val*.

**Headless:** ett inskick från en annan domän än sajtens (`Origin` skiljer sig från sajtens domän) sparar inget samtycke. Samtyckeskakan hör till WordPress-domänen och följer inte med, så *Inget val* vore fel. En frontend som ändå skickar med kakan kan slå på det med filtret:

```php
add_filter( 'relativt_form_store_cookie_consent', fn( $store, $form_id ) => true, 10, 2 );
```

Filtret körs bara för formulär som har inställningen på – det kan stänga av sparandet men inte slå på det för ett formulär med inställningen av. Inskick utan lagring (*Spara inskick* av) sparar heller inget.

## Cloudflare Turnstile

Ett extra spamskydd ovanpå honungsfällan och spärrarna, för formulär som behöver det. **Avstängt som standard** – ingenting ändras på en sajt som inte slår på det.

1. Skapa en widget i Cloudflare (Turnstile → Add widget) för sajtens domän och, för headless, frontendens domän.
2. Lägg nycklarna under **Formulär → Standardvärden**, eller – bättre för secret – i `wp-config.php`. Konstanterna vinner över fälten i wp-admin:

```php
define( 'RELATIVT_FORM_TURNSTILE_SITE_KEY', '0x4AAAA…' );
define( 'RELATIVT_FORM_TURNSTILE_SECRET', '0x4AAAA…' );
```

3. Kryssa i **Kräv Turnstile** under formulärets flik **Skydd**.

Secret skrivs aldrig ut i wp-admin efter att den sparats, och följer aldrig med i formulärexporten (valet Kräv Turnstile gör det).

**Saknas en nyckel** skickas formuläret som vanligt, utan Turnstile, och formuläret i wp-admin visar en notis om vilken nyckel som saknas. Hellre ett formulär utan extra skydd än ett som inte går att skicka.

**Om Cloudflare inte går att nå** – nätverksfel, timeout, ett svar som inte är JSON – släpps inskicket igenom (*fail open*), felet loggas via `error_log` och en notis visas i formulär- och inskicksvyerna tills en verifiering lyckas igen. Skälet: det felet kan en angripare inte framkalla, det är servern som pratar med Cloudflare. Det uppstår vid ett riktigt avbrott eller när webbhotellet spärrar utgående trafik, och då vore ett stängt formulär – leads som tyst uteblir – värre än ett formulär med de fyra vanliga skydden kvar. Ett uttryckligt nej från Cloudflare avvisar däremot alltid inskicket (`403`, kod `turnstile`). Avvisar Cloudflare själva secret syns det också som notis, eftersom varje inskick då stoppas.

Servern kontrollerar Turnstile **efter** honungsfälla, nonce, tidsspärr och frekvensspärr. Turnstile-tokens kan bara verifieras en gång, och JS gör tyst om ett inskick som stoppats av tidsspärren – låg kontrollen före skulle omsändningen falla på en redan förbrukad token.

Testnycklar från Cloudflare för utveckling: site key `1x00000000000000000000AA` passerar alltid, `2x00000000000000000000AB` blockerar alltid; secret `1x0000000000000000000000000000000AA` godkänner alltid.

## Event

Vid lyckat inskick sänds ett event på `document`, så spårning kan hängas på utan att bakas in i motorn:

```js
document.addEventListener('relativt-form:success', function (e) {
  // e.detail.formId — formulärets id
  // e.detail.root   — formulärets rot-element
});
```

Flerstegsformulär sänder dessutom `relativt-form:step` när ett nytt steg visas (`step`, `total`, `title`, `direction`) och `relativt-form:step-leave` innan ett steg lämnas (med `waitUntil()` för egna animationer). Båda sänds på formulärets rot och bubblar till `document`. Se [docs/flerstegsformular.md](docs/flerstegsformular.md#spårning-var-hoppar-besökarna-av).

## Headless: rendera formuläret själv

En frontend som inte laddar pluginets CSS och JS – t.ex. Next.js på en annan domän – kan rendera formuläret själv och prata direkt med REST-API:et. Fälten definieras fortfarande på ett ställe, i wp-admin; frontend hämtar definitionen.

### Endpoints

| Metod | Rutt | Gör |
|---|---|---|
| `GET` | `/wp-json/relativt-form/v1/form/<id>` | Formulärdefinitionen. Bara publicerade formulär, annars `404`. |
| `GET` | `/wp-json/relativt-form/v1/token?form=<id>` | `{ nonce, ts, sig }` för ett inskick. |
| `POST` | `/wp-json/relativt-form/v1/submit` | Själva inskicket, JSON. |

Alla tre tar sedan 1.15.0 emot `lang` (`?lang=en` på GET-rutterna, `"lang": "en"` i inskickets kropp): Polylangs språkkod, eller en WordPress-locale på sajter utan Polylang. Då kommer motorns texter – `messages`, fallbacks, stegräknaren, felen från spärrarna – på det språket. Ett okänt värde ignoreras och utan `lang` är svaren som förut. Se [docs/flersprakiga-sajter.md](docs/flersprakiga-sajter.md#headless).

Definitionen innehåller fälten (som byggaren sparat dem, rubriker inräknade; `choices` är alltid ett objekt värde → etikett, efter filtret `relativt_form_field_choices` med post-ID 0; fält med spärrade alternativ får `disabled_choices`), knapp-, tack- och samtyckestexter, felmeddelandena efter filtret `relativt_form_messages`, honungsfältets namn, Turnstile-läget och sajtens REST-rot. Mottagare, regler, avsändare, ämnesrad, lagringsval och nycklar följer **aldrig** med – svaret är publikt och kan cachas av vem som helst.

**CORS behöver ingen kod.** WordPress-kärnan speglar `Origin` på `/wp-json/` och svarar på preflight med `Access-Control-Allow-Headers: … Content-Type`. Det fungerar alltså även när frontend ligger på en annan domän än WordPress. Bygg ingen egen CORS-lösning ovanpå.

### Flödet

1. **Hämta definitionen vid bygget** (eller med ISR) och rendera fälten. Honungsfältet (`honeypot`, i dag `xf_website`) renderas som ett textfält med samma namn, flyttat utanför skärmen – inte `display: none`, en del bottar hoppar över helt dolda fält. Villkorliga fält (`cond_field`/`cond_value`) utvärderas med samma regel som servern: fältet visas om **antingen** det tekniska värdet **eller** etiketten på det styrande fältet matchar något av de kommaseparerade värdena i `cond_value` (skiftlägesokänsligt); tomt `cond_value` = det styrande fältet ska bara ha ett värde. Dolda fält skickas inte med.
2. **Hämta token vid första fokus/input**, inte vid sidladdning – nonce har en livslängd och sidan kan vara cachad. Tidsspärren (3 s) mäts från token. Svaret skickas med `Cache-Control: no-store` (från 1.12.2), men lägg ändå en unik parameter (`&_=<tid>`) och `cache: 'no-store'` på anropet, så att inte en egen proxy eller CDN mellan frontend och WordPress serverar ett gammalt svar – en cachad nonce avvisas med `nonce` när den är äldre än 12–24 timmar.
3. **POST `/submit` med JSON.** `credentials: 'omit'` räcker. `page` är frontendens egen adress. Värden: valfält skickar det tekniska värdet (nyckeln i `choices`), Flerval en array av värden, Kryssruta `"1"` eller `""`.
4. **Hantera svaren som pluginets egen JS:**
   - `200 { ok: true, title, text, redirect? }` → visa tacktexten (eller följ `redirect`, om frontend vill).
   - `422 { errors: { <nyckel>: <text> } }` → fältfel per nyckel (`xf_consent` för samtyckesrutan).
   - `425 { code: "toofast", retry_after }` → vänta `retry_after` sekunder och skicka om, högst två gånger.
   - `403 { code: "nonce" }` → hämta ny token och skicka om, en gång.
   - `403 { code: "turnstile" }` → återställ widgeten, visa `message` vid den.
   - övrigt (`429 rate`, `400 sig`, `404`, `500 mail`) → visa `message`, annars `texts.error`.
5. **Posta direkt från webbläsaren till WordPress, inte via en server-proxy** (t.ex. en Next route handler). Bakom en proxy delar alla besökare proxyns IP, och frekvensspärren – fem inskick per tio minuter – gäller då hela sajten på en gång. Ligger WordPress själv bakom en proxy/CDN pekar sajten ut rätt header med `relativt_form_client_ip` (se [Filter](#filter)).
6. **UTM:** utan pluginets JS skrivs ingen `xf_src`-kaka. Frontend kan skicka `utm` själv i samma format (`utm_source`, `utm_medium`, `utm_campaign`, `utm_term`, `utm_content`, `gclid`, `fbclid`, `landing`, `referrer`); annars är fälten tomma i mailet. Inget mer behövs. Samma samtyckesregler gäller som för pluginets eget skript – servern kan inte kontrollera samtycket, så det är frontendens ansvar: skicka `gclid`/`fbclid` bara med samtycke till marknadsföring, och spara inga värden mellan sidvisningar utan samtycke. Se [Kampanjkakan och samtycke](#kampanjkakan-och-samtycke).
7. **Autofyll:** fältens `autocomplete` är färdigt att sätta som attribut (`''` = inget attribut), se [Autofyll](#autofyll).
8. **Bekräftelsefält** (`type: 'confirm'`): rendera som `confirm_type`, och inte alls om den är tom. Skicka värdet under bekräftelsens egen nyckel – servern jämför och svarar med fel på den nyckeln. Se [Bekräftelsefält](#bekräftelsefält).

**Turnstile i headless:** är `turnstile.enabled` sant renderar frontend widgeten med `turnstile.site_key` (lägg till frontendens domän på widgeten hos Cloudflare) och skickar token som `turnstile`. Återställ widgeten efter varje slutgiltigt misslyckat svar – men inte vid de tysta omförsöken för `toofast` och `nonce`, där är token fortfarande oanvänd.

**Bakom ett webbhotells CDN** är det inte alltid dokumenterat vilken header som bär besökarens IP. LiteSpeed-servrar skriver ofta själva om `REMOTE_ADDR` från betrodda CDN:er, och då behövs inget filter alls. Kontrollera en gång på sajten innan filtret läggs in: logga tillfälligt `$_SERVER['REMOTE_ADDR']` och kandidatheadrarna vid ett inskick från en känd IP,

```php
add_action( 'rest_api_init', fn() => error_log( wp_json_encode( array_intersect_key( $_SERVER,
	array_flip( [ 'REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP', 'HTTP_TRUE_CLIENT_IP' ] ) ) ) ) );
```

och peka bara om filtret om `REMOTE_ADDR` visar CDN:ets adress. Ta bort loggningen efteråt – IP-adresser är personuppgifter.

### TypeScript

```ts
export type FieldType =
  | 'text' | 'email' | 'tel' | 'url' | 'number' | 'date' | 'textarea'
  | 'select' | 'buttons' | 'radio' | 'checkboxes' | 'checkbox' | 'hidden' | 'heading'
  | 'confirm';

export interface FormField {
  type: FieldType;
  key: string;                       // tom för heading
  label: string;
  show_label: boolean;
  placeholder: string;
  help: string;
  choices: Record<string, string>;   // värde => etikett, {} om inga val
  default: string;
  required: boolean;
  width: 'full' | 'half' | 'third';
  cond_field: string;
  cond_value: string;
  autocomplete: string;              // färdigt värde för attributet, '' = inget
  phone_country: boolean;            // telefonfält med landsväljare (1.12.0)
  phone_default: string;             // ISO-kod för förvalt land, '' = sajtens standard
  confirm: string;                   // bekräftelsefält (1.13.0): originalets nyckel, annars ''
  confirm_type: string;              // originalets typ – rendera som den; '' = rendera inte
}

export interface FormDefinition {
  id: number;
  title: string;
  fields: FormField[];
  texts: {
    submit: string; sending: string;
    thanks_title: string; thanks_text: string;
    error: string; redirect: string;
    consent: string;                 // html
    consent_box: boolean;
  };
  messages: Record<string, string>;  // required, email, tel, …, turnstile
  honeypot: string;
  turnstile: { enabled: boolean; site_key: string };
  rest: string;                      // slutar med /
}

export type SubmitResult =
  | { ok: true; title: string; text: string; redirect?: string }
  | { ok: false; errors: Record<string, string> }
  | { ok: false; code?: string; message?: string };

type Token = { nonce: string; ts: number; sig: string };

export const getForm = (wp: string, id: number): Promise<FormDefinition> =>
  fetch(`${wp}/wp-json/relativt-form/v1/form/${id}`).then((r) => {
    if (!r.ok) throw new Error(`Formulär ${id}: ${r.status}`);
    return r.json();
  });

const getToken = (def: FormDefinition): Promise<Token> =>
  fetch(`${def.rest}token?form=${def.id}`, { credentials: 'omit' }).then((r) => r.json());

/** Hämta token vid första fokus och skicka in den här, så mäts tidsspärren rätt. */
export async function submit(
  def: FormDefinition,
  fields: Record<string, string | string[]>,
  opts: { token: Promise<Token>; turnstile?: string; consent?: boolean; honeypot?: string; utm?: Record<string, string> },
): Promise<SubmitResult> {
  let token = await opts.token;

  for (let attempt = 0; attempt < 3; attempt++) {
    const res = await fetch(`${def.rest}submit`, {
      method: 'POST',
      credentials: 'omit',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        form: def.id,
        fields,
        utm: opts.utm ?? {},
        page: window.location.origin + window.location.pathname,
        [def.honeypot]: opts.honeypot ?? '',
        xf_consent: opts.consent ? 1 : 0,
        ...(opts.turnstile !== undefined ? { turnstile: opts.turnstile } : {}),
        ...token,
      }),
    });
    const data = await res.json().catch(() => ({ ok: false }));

    if (data?.code === 'toofast' && attempt < 2) {
      await new Promise((r) => setTimeout(r, Math.min(10, Number(data.retry_after) || 3) * 1000 + 250));
      continue;
    }
    if (data?.code === 'nonce' && attempt === 0) {
      token = await getToken(def);
      continue;
    }
    return data as SubmitResult; // vid ok:false: återställ Turnstile-widgeten
  }
  return { ok: false, message: def.texts.error };
}
```

## Flytta ett formulär mellan sajter

**Formulär → hovra över formuläret → Exportera JSON.** På den nya sajten: **Formulär → Importera**.

Formuläret skapas som utkast med en ny shortcode. Ingenting skrivs över.

Importen läser aldrig in fältnamn rakt av — allt passerar en vitlista, och det som inte står i den kastas. Exporten innehåller bara definitionen, aldrig inskicken: de är personuppgifter och hör hemma i CSV-exporten.

**Kontrollera alltid mottagaradresserna efter en import.** De följer med från sajten filen kom ifrån.

**Koppla inskicket till sidan** följer med när den är på. Webhookens adress och huvudnamn följer med, men aldrig av/på eller hemligheten: ett importerat formulär skickar ingenting förrän någon slagit på webhooken. Signaturerna i formulärets markup bygger på sajtens salter, så töm sidcachen på den nya sajten, och uppdatera formulär-id:n i sajtens egen kod – importen ger formuläret ett nytt id.

## Standardvärden

**Formulär → Standardvärden** sätter avsändare, tacktexter och samtyckestext en gång per sajt. Ett formulär som lämnar motsvarande fält tomt ärver värdet därifrån. Formulärets eget värde vinner alltid.

## Personuppgifter

Inskicken innehåller personuppgifter. Pluginet gör det här; integritetspolicyn, den rättsliga grunden och avtalen med webbhotell och e-postleverantör är sajtens.

**Begäran om registerutdrag eller radering.** Inskicken ingår i WordPress egna verktyg: **Verktyg → Exportera personuppgifter** och **Verktyg → Radera personuppgifter**. Ett inskick hittas om adressen står i något av formulärets e-postfält, oavsett versaler – en adress som bara nämns i ett meddelande räknas inte. Exporten tar med fältvärdena och metadatan (sida, sidtitel och post-ID om formuläret kopplar inskicket till sidan, samtycke, webbläsare, IP om den sparats, kampanjdata) och, för inskick som har det, [cookie-samtycket](#cookie-samtycket-i-inskicket). Raderingen tar bort inskicken helt. Måste ett inskick sparas av annat skäl:

```php
add_filter( 'relativt_form_privacy_erase', fn( $erase, $entry_id ) =>
	/* t.ex. inskick som hör till en pågående affär */ $erase, 10, 2 );
```

Inskick som hålls kvar redovisas i verktyget.

**Samtyckesrutan.** Är **Kräv ikryssad ruta** på sparas *Godkänt:* och samtyckestexten som gällde med inskicket, och visas i inskicket, mailet och CSV-exporten. Tidpunkten är inskickets datum och tid. Utan rutan sparas inget samtycke – texten under knappen är då bara information. För de flesta kontaktformulär är den rättsliga grunden en förfrågan eller berättigat intresse, och då behövs ingen ruta alls.

**IP-adress.** Sparas bara om **Spara IP-adress** är på för formuläret – av som standard sedan 1.8.0. Frekvensspärren mot spam använder IP-adressen ändå, men bara som en hash i en tillfällig spärr. Formulär som sparats tidigare behåller sitt val.

**Webhook.** Har ett formulär webhooken på skickas inskicken vidare till en extern tjänst, och WordPress förslag till integritetspolicy får ett avsnitt om det. Integritetsverktyget raderar inskicket i WordPress, men inte det som redan skickats vidare.

**Gallring.** Inskick raderas efter **Radera inskick efter (dagar)**, 365 som standard. 0 betyder aldrig.

## Tidszon

Tidsstämplarna – Datum och Tid i mailen och inskicksvyn, inskickens publiceringstid, CSV-exporten – följer **sajtens tidszonsinställning**, precis som resten av WordPress.

Visar inskicken rätt datum men fel klockslag står sajten nästan säkert kvar på UTC, som är standardläget på en ny WordPress-installation. Ställ **Inställningar → Allmänt → Tidszon** till *Stockholm* – gör det till en punkt i lanseringschecklistan. Redan sparade inskick behåller stämpeln de fick.

## E-post

Motorn anropar `wp_mail()` och bryr sig inte om vad som ligger bakom. På en sajt utan SMTP skickar WordPress direkt från webbservern, vilket ofta landar i skräpposten — koppla på en riktig avsändartjänst innan lansering.

Avsändaradressen måste ligga på en domän som är verifierad hos leverantören. Svara-till sätts alltid till besökarens adress, så mottagaren kan svara direkt ur mailet.

Misslyckas ett mail sparas inskicket ändå (om lagringen är på) och en varning visas i formulär- och inskicksvyerna i wp-admin, med länk till de drabbade inskicken. Ett trasigt SMTP ska synas samma dag, inte upptäckas när kunden undrar var alla leads tog vägen.

## Tester

```bash
npm ci
npx playwright install chromium

php tests/server-test.php   # 1835 assertions: validering, villkor, routing, mail, rendering, REST-flödet, definitionen, Turnstile, import, statistik, flersteg, språk, dynamiska alternativ, webhook, cookie-samtycket, regression mot 1.15.0 (även med Relativt Cookie Consent)
npx playwright test         # 454 tester i riktig webbläsare, desktop och mobil
```

Har du redan en Chromium på maskinen som Playwright inte installerat själv, peka ut den med `CHROMIUM_PATH=/sökväg/till/chrome npx playwright test`. Utan variabeln används Playwrights egen.

IDN-testet (`kontakt@räksmörgås.se`) hoppas över om PHP-tillägget `intl` saknas, eftersom motorn hoppar över punycode-översättningen i samma läge. CI installerar `intl`, så den vägen testas där.

Demon som webbläsartesterna körs mot genereras av den riktiga renderaren via reflektion (`php tests/build-demo.php`). Den kan alltså inte glida ifrån koden. Cloudflares Turnstile-skript ersätts där av en stub med samma yta, så testerna inte beror på nätverket. Statistiksidan får en egen demo med påhittade inskick på samma sätt (`php tests/build-stats-demo.php` → `demo-stats.html`). Ikonerna på knappen och ikonväljaren har en egen (`php tests/build-icon-demo.php` → `demo-icons.html`); väljaren där är en modell av ACF:s markup, eftersom ACF Pro inte finns i CI. Bekräftelsefälten likaså (`php tests/build-confirm-demo.php` → `demo-confirm.html`), och flerstegsformulären (`php tests/build-multistep-demo.php` → `demo-multistep.html`).

**Befintliga formulär får inte ändras av misstag.** `tests/fixtures/render-1.13.0.json` är markupen för ett antal formulär (och en headless-definition) som den såg ut i 1.13.0, genererad av `tests/render-snapshots.php` innan flerstegsstödet byggdes. `server-test.php` renderar samma formulär med dagens kod och kräver att resultatet är byte för byte identiskt. Ändras markupen avsiktligt: generera ett nytt facit och skriv varför i CHANGELOG.

**Sajter utan Polylang får inte påverkas av språkstödet.** `tests/fixtures/i18n-1.14.0.json` är allt en besökare kunde få se i 1.14.0 – texterna, konfigurationen till skriptet, markup och svaren från `/form`, `/token` och `/submit`, spärr för spärr – genererat av `tests/i18n-snapshots.php` innan språkstödet byggdes. `server-test.php` kör samma sak med dagens kod, i en ren process utan Polylang, och kräver att allt är identiskt; det enda som får tillkomma är `lang` i konfigurationen. Fallet med Polylang körs mot `tests/polylang-mock.php`, som efterliknar de delar av Polylang språkstödet vilar på. Webbläsartesterna får en svensk och en engelsk sida (`php tests/build-i18n-demo.php` → `demo-i18n-sv.html` och `demo-i18n-en.html`) där serverns svar är inspelade från den riktiga `rest_submit()` och väljs efter det språk skriptet faktiskt skickar.

**Befintliga formulär ska bete sig exakt som i 1.15.0.** `tests/fixtures/regression-1.15.0.json` genererades av `tests/regression-snapshots.php` mot 1.15.0-koden (`git archive v1.15.0`). Det kör representativa formulär – kontaktformulär med villkor och mottagarregel, alla fälttyper med samtyckesruta, flersteg, bekräftelsefält, Turnstile, kampanjdata med och utan klick-id, utan lagring och med Polylang – genom hela kedjan och samlar markup, skriptets konfiguration, svaren från `/form`, `/token` och `/submit`, mejlet, det sparade inskicket, CSV-raden, inskicksvyn, integritetsexporten och JSON-exporten. `server-test.php` kör samma sak med dagens kod i egna processer och kräver att allt är identiskt. Sedan 1.18.0 körs fallen två gånger till med Relativt Cookie Consent aktivt: med formulärens inställning för cookie-samtycket av (`php tests/regression-snapshots.php rcc`), där allt ska vara identiskt med 1.15.0, och med den på (`rcc-pa`), där exakt det 1.18.0 lägger till plockas bort – metafältet, två CSV-kolumner, en tabell i vyn, två rader i integritetsexporten och inställningen i JSON-exporten – och resten ska vara identiskt. Dynamiska alternativ och sidkontext har egna demosidor (`php tests/build-dynamic-demo.php` → `demo-dynamic.html`, `demo-dynamic-steps.html` och `demo-dynamic-115.html`, den sista med JS:en från 1.15.0 i `tests/fixtures/relativt-formular-1.15.0.js`), och webhooken en (`php tests/build-webhook-demo.php` → `demo-webhook.html`) som visar att adressen och hemligheten aldrig når webbläsaren.

Båda sviterna kör automatiskt vid varje push. Servertesterna körs mot PHP 8.0, 8.2 och 8.4 — det är den matrisen som bevisar `Requires PHP: 8.0`, inte headern i sig.

## Släppa en ny version

1. Ändra koden, kör testerna lokalt.
2. Höj versionen på **tre** ställen: `Version`-headern och konstanten `RELATIVT_FORM_VERSION` i `relativt-formular.php`, samt `Stable tag` i `readme.txt`. `release.yml` vägrar tagga om något av dem inte stämmer, så en miss stannar i CI i stället för på kundsajterna.
3. Skriv en ny rubrik överst i `CHANGELOG.md`.
4. Commit, push.
5. Tagga och skjut upp taggen:

```bash
git tag v1.0.1
git push origin v1.0.1
```

Resten sköter `release.yml`: den kontrollerar att taggen matchar Version-headern, kör servertesterna, bygger zippen och publicerar releasen med zippen bifogad och changelog-avsnittet som beskrivning. Sist i beskrivningen skrivs zippens SHA-256 (`SHA256: …`).

**Uppdateraren installerar inget utan den summan.** Från 1.12.1 hämtar den zippen själv, jämför dess SHA-256 med release-texten (och GitHubs egen summa för tillgången) och vägrar installera om något inte stämmer. Paketet måste också ligga på `github.com` under repots egen sökväg. Publicerar du en release för hand, utan `release.yml`, måste zippen därför bifogas och raden `SHA256: <64 tecken>` stå på en egen rad i beskrivningen – annars erbjuds ingen uppdatering. Skyddet hindrar en manipulerad nedladdning och en pekad-om adress; det hjälper inte om någon tar över GitHub-kontot och publicerar en egen release. Slå därför på tvåfaktorsinloggning och skydda taggarna `v*` under repots inställningar.

Kundsajterna ser uppdateringen inom tolv timmar — uppdateraren cachar GitHub-svaret så länge. Ska den fram direkt: **Insticksprogram → Sök efter uppdateringar**, eller töm transienten `relativt_form_release_*`.

**Om taggen inte stämmer med header, konstant och Stable tag faller releasen med flit.** En sajt som installerat v1.0.1 medan filen inuti säger 1.0.0 blir annars erbjuden samma uppdatering om och om igen — och en konstant som släpar efter serverar gammal JS ur webbläsarcachen efter uppdateringen.

## Licens

GPL-2.0-or-later.
