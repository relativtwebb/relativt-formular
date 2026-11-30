<?php
/**
 * Motorn i Relativt Formulär.
 *
 * Registrerar posttyper, fältgrupper, shortcode och REST-rutter, renderar
 * formulären och tar emot inskicken. Laddas av relativt-formular.php – den
 * här filen startar ingenting på egen hand.
 *
 * @package Relativt_Formular
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Skydd mot dubbel inläsning. Laddas filen två gånger – pluginet aktivt
 * samtidigt som en kopia ligger kvar i mu-plugins – skulle
 * klassdeklarationen annars ge ett fatalt fel.
 *
 * OBS: skyddet MÅSTE se ut så här. PHP tidigbinder klassdeklarationer på
 * toppnivå redan vid kompileringen, alltså innan en enda rad i filen körts.
 * En vakt av typen `if (class_exists(...)) return;` FÖRE klassen ser därför
 * alltid sin egen klass som redan definierad, filen returnerar direkt och
 * raden längst ned som startar motorn nås aldrig. Klassen finns – men
 * ingenting händer. Genom att i stället göra själva deklarationen villkorlig
 * blir den runtime-bunden, och då fungerar både skyddet och uppstarten.
 */
if ( ! class_exists( 'Relativt_Form', false ) ) :

final class Relativt_Form {

	public const CPT_FORM     = 'relativt_form';

	/** ACF-nyckeln för ikonväljaren. Väljarens CSS riktas mot den. */
	public const ICON_FIELD_KEY = 'field_xf_submit_icon';

	/** ACF-nycklarna för ikonväljarna på Nästa- och Tillbaka-knapparna (1.14.0). */
	public const NEXT_ICON_FIELD_KEY = 'field_xf_step_next_icon';
	public const PREV_ICON_FIELD_KEY = 'field_xf_step_prev_icon';

	/**
	 * Flerstegsformulärens val (1.14.0): stegindikator och animation.
	 * Första nyckeln i varje lista är förvalet.
	 */
	public const STEP_INDICATORS = [
		'bar'  => 'Stapel och text (Steg 2 av 4)',
		'text' => 'Bara text',
		'none' => 'Ingen (läses ändå upp för skärmläsare)',
	];
	public const STEP_ANIMATIONS = [
		'slide' => 'Glid och tona',
		'fade'  => 'Tona',
		'none'  => 'Ingen',
	];

	/** Antal renderingar per formulär under den här sidladdningen (för unika id på <form>). */
	private static array $render_count = [];
	public const CPT_ENTRY    = 'relativt_entry';
	public const REST_NS      = 'relativt-form/v1';
	public const CRON_HOOK    = 'relativt_form_cleanup';
	public const NONCE_ACTION = 'relativt_form_submit';

	/** Minsta antal sekunder mellan att token hämtas och formuläret skickas. */
	private const MIN_SECONDS = 3;

	/** Headers som håller token-svaret utanför sid- och CDN-cacher. */
	public const NO_CACHE_HEADERS = [
		'Cache-Control'             => 'no-store, no-cache, must-revalidate, max-age=0, private',
		'Pragma'                    => 'no-cache',
		'Expires'                   => 'Wed, 11 Jan 1984 05:00:00 GMT',
		'X-LiteSpeed-Cache-Control' => 'no-cache',
	];

	/** Max antal inskick per IP inom fönstret nedan. */
	private const RATE_LIMIT   = 5;
	private const RATE_WINDOW  = 600; // 10 minuter.

	/** Cloudflares verifieringsendpoint för Turnstile-tokens. */
	private const TURNSTILE_VERIFY = 'https://challenges.cloudflare.com/turnstile/v0/siteverify';

	/** Senaste problemet med Turnstile-verifieringen, för admin-notisen. */
	private const TURNSTILE_ISSUE = 'relativt_form_turnstile_issue';

	/** Fälttyper som har valbara alternativ. */
	private const CHOICE_TYPES = [ 'select', 'buttons', 'radio', 'checkboxes' ];

	/**
	 * Sidkontext (1.16.0). Namnet på det dolda fält som bär post-ID:t och dess
	 * signatur i inskicket. Det ligger bland fälten i stället för i en egen
	 * nyckel, eftersom JS före 1.16.0 redan skickar med alla fält som har
	 * data-xf-key: ny markup fungerar därmed även med gammal, cachad JS.
	 * Fältnyckeln är reserverad.
	 */
	public const POST_FIELD = '_xf_post';

	/**
	 * Fälttyper som kan följas på statistiksidan. Bara fält med ett begränsat
	 * antal värden som formulärbyggaren själv bestämt (plus dolda fält, som
	 * sätts via shortcode eller URL) – aldrig fritext som namn eller e-post.
	 */
	public const STATS_TYPES = [ 'select', 'buttons', 'radio', 'checkboxes', 'checkbox', 'hidden' ];

	/**
	 * Fälttyper som inte tar emot användarinmatning. 'step' (1.14.0) är
	 * avgränsaren mellan stegen i ett flerstegsformulär; är flerstegsläget av
	 * ritas den som en rubrik.
	 */
	private const STATIC_TYPES = [ 'heading', 'step' ];

	/**
	 * Fälttyper som ett bekräftelsefält (1.13.0) kan upprepa. Bara enradiga
	 * fält där det går att skriva fel: en textruta upprepar ingen, och ett
	 * val behöver ingen bekräftelse.
	 */
	public const CONFIRM_TARGETS = [ 'text', 'email', 'tel', 'url', 'number', 'date' ];

	/**
	 * Max antal länkar i en textruta innan inskicket avvisas. Länkspam är den
	 * vanligaste sortens skräp som tar sig förbi honungsfälla och tidsspärr.
	 * Justeras med filtret relativt_form_max_links; 0 stänger av kontrollen.
	 */
	private const MAX_LINKS = 3;

	/**
	 * Gallringstid i dagar när formuläret saknar ett eget värde. Samma siffra
	 * som byggaren visar som standard – före 1.8.0 betydde ett saknat värde
	 * i stället "radera aldrig", fast byggaren visade 365.
	 */
	public const DEFAULT_RETENTION = 365;

	/** Inskick per omgång i WordPress verktyg för export och radering av personuppgifter. */
	private const PRIVACY_BATCH = 50;

	/**
	 * Värden för autocomplete-attributet som byggaren erbjuder (WCAG 1.3.5,
	 * Identifiera syftet med inmatning). Tokens enligt HTML-standarden.
	 */
	public const AUTOCOMPLETE = [
		'name'               => 'Namn',
		'given-name'         => 'Förnamn',
		'family-name'        => 'Efternamn',
		'organization'       => 'Företag/organisation',
		'organization-title' => 'Titel/roll',
		'email'              => 'E-post',
		'tel'                => 'Telefon',
		'url'                => 'Webbadress',
		'street-address'     => 'Gatuadress',
		'postal-code'        => 'Postnummer',
		'address-level2'     => 'Ort',
		'country-name'       => 'Land',
	];

	/**
	 * Gissning för textfält med valet Automatiskt, på fältnyckeln utan
	 * bindestreck och understreck. Bara entydiga namn – en felaktig gissning
	 * är värre än ingen, eftersom webbläsaren då fyller i fel uppgift.
	 */
	private const AUTOCOMPLETE_GUESS = [
		'name'               => [ 'namn', 'name', 'fullname', 'fulltnamn', 'dittnamn', 'kontaktperson' ],
		'given-name'         => [ 'fornamn', 'firstname', 'givenname' ],
		'family-name'        => [ 'efternamn', 'lastname', 'surname', 'familyname' ],
		'organization'       => [ 'foretag', 'foretagsnamn', 'company', 'companyname', 'organisation', 'organization', 'organisationsnamn', 'bolag' ],
		'organization-title' => [ 'titel', 'jobtitle', 'befattning', 'yrkestitel' ],
		'street-address'     => [ 'adress', 'address', 'gatuadress', 'streetaddress' ],
		'postal-code'        => [ 'postnummer', 'postnr', 'zip', 'zipcode', 'postcode', 'postalcode' ],
		'address-level2'     => [ 'ort', 'postort', 'stad', 'city' ],
		'country-name'       => [ 'land', 'country' ],
	];

	/**
	 * Länderna i landsväljaren för telefonfält (1.12.0): ISO 3166-1-kod =>
	 * svenskt namn och landsnummer utan plus. Norden först, sedan resten i
	 * svensk alfabetsordning. Delas av byggaren, renderaren och exporten.
	 * Filtret relativt_form_phone_countries lägger till, tar bort eller
	 * sorterar om – samma form som nedan. Flaggan räknas ut ur koden.
	 */
	private const PHONE_COUNTRIES = [
		'SE' => [ 'Sverige', '46' ],
		'NO' => [ 'Norge', '47' ],
		'DK' => [ 'Danmark', '45' ],
		'FI' => [ 'Finland', '358' ],
		'IS' => [ 'Island', '354' ],
		'AL' => [ 'Albanien', '355' ],
		'AD' => [ 'Andorra', '376' ],
		'AU' => [ 'Australien', '61' ],
		'BE' => [ 'Belgien', '32' ],
		'BA' => [ 'Bosnien och Hercegovina', '387' ],
		'BR' => [ 'Brasilien', '55' ],
		'BG' => [ 'Bulgarien', '359' ],
		'CY' => [ 'Cypern', '357' ],
		'EE' => [ 'Estland', '372' ],
		'FR' => [ 'Frankrike', '33' ],
		'AE' => [ 'Förenade Arabemiraten', '971' ],
		'GR' => [ 'Grekland', '30' ],
		'HK' => [ 'Hongkong', '852' ],
		'IN' => [ 'Indien', '91' ],
		'IE' => [ 'Irland', '353' ],
		'IL' => [ 'Israel', '972' ],
		'IT' => [ 'Italien', '39' ],
		'JP' => [ 'Japan', '81' ],
		'CA' => [ 'Kanada', '1' ],
		'CN' => [ 'Kina', '86' ],
		'HR' => [ 'Kroatien', '385' ],
		'LV' => [ 'Lettland', '371' ],
		'LI' => [ 'Liechtenstein', '423' ],
		'LT' => [ 'Litauen', '370' ],
		'LU' => [ 'Luxemburg', '352' ],
		'MT' => [ 'Malta', '356' ],
		'MX' => [ 'Mexiko', '52' ],
		'ME' => [ 'Montenegro', '382' ],
		'NL' => [ 'Nederländerna', '31' ],
		'MK' => [ 'Nordmakedonien', '389' ],
		'NZ' => [ 'Nya Zeeland', '64' ],
		'PL' => [ 'Polen', '48' ],
		'PT' => [ 'Portugal', '351' ],
		'RO' => [ 'Rumänien', '40' ],
		'CH' => [ 'Schweiz', '41' ],
		'RS' => [ 'Serbien', '381' ],
		'SG' => [ 'Singapore', '65' ],
		'SK' => [ 'Slovakien', '421' ],
		'SI' => [ 'Slovenien', '386' ],
		'ES' => [ 'Spanien', '34' ],
		'GB' => [ 'Storbritannien', '44' ],
		'ZA' => [ 'Sydafrika', '27' ],
		'KR' => [ 'Sydkorea', '82' ],
		'CZ' => [ 'Tjeckien', '420' ],
		'TR' => [ 'Turkiet', '90' ],
		'DE' => [ 'Tyskland', '49' ],
		'UA' => [ 'Ukraina', '380' ],
		'HU' => [ 'Ungern', '36' ],
		'US' => [ 'USA', '1' ],
		'AT' => [ 'Österrike', '43' ],
	];

	/** Kampanjkakan. Namnet speglas i JS (COOKIE) och i cookie-deklarationen. */
	public const SOURCE_COOKIE = 'xf_src';

	/**
	 * Samtyckeskategorier för kampanjkakans två delar – någon av kategorierna
	 * i listan räcker. Namnen är de som Relativt Cookie Consent och WP Consent
	 * API delar (statistics, marketing …). Justeras med filtret
	 * relativt_form_consent_categories.
	 *
	 *   attribution – UTM-parametrar, landningssida och hänvisande sida.
	 *   click_ids   – gclid och fbclid. Annonsplattformarnas egna
	 *                 identifierare för ett enskilt klick, alltså marknadsföring.
	 */
	public const CONSENT_CATEGORIES = [
		'attribution' => [ 'statistics', 'marketing' ],
		'click_ids'   => [ 'marketing' ],
	];

	/**
	 * Besökarens cookie-samtycke i inskicket (1.18.0): metafältet på
	 * inskicket. Hålls utanför _xf_meta, så att mailet, webhooken och
	 * relativt_form_submitted får exakt samma metadata som förut.
	 */
	public const COOKIE_CONSENT_META = '_xf_cookie_consent';

	/** Kategorierna som sparas, med etiketter för vyn, CSV:n och integritetsexporten. */
	public const COOKIE_CONSENT_CATEGORIES = [
		'statistics' => 'statistik',
		'marketing'  => 'marknadsföring',
	];

	/** Lägena: godkänt, nekat, och inget val (kakan saknas eller gäller en äldre samtyckesversion). */
	public const COOKIE_CONSENT_STATES = [
		'granted' => 'Godkänt',
		'denied'  => 'Nekat',
		'none'    => 'Inget val',
	];

	/** Formulärdefinitioner per formulär-id, cachade för sidladdningen. */
	private static array $fields_cache = [];

	private static ?self $instance = null;

	public static function instance(): self {
		return self::$instance ??= new self();
	}

	private function __construct() {
		add_action( 'init', [ $this, 'register_post_types' ] );
		add_action( 'init', [ $this, 'register_shortcode' ] );
		add_action( 'acf/init', [ $this, 'register_fields' ] );

		/*
		 * Fältgrupperna hör bara hemma i formulärredigeraren. Sidbyggare som
		 * listar alla ACF-grupper (t.ex. Oxygens dynamiska data) visar annars
		 * formulärens inställningar som valbara fält på hela sajten.
		 * Prioritet 30: ACF lägger till lokalt registrerade grupper på 20.
		 */
		add_filter( 'acf/load_field_groups', [ $this, 'scope_field_groups' ], 30 );
		add_action( 'rest_api_init', [ $this, 'register_routes' ] );
		add_action( 'wp_enqueue_scripts', [ $this, 'register_assets' ] );

		/*
		 * WP Consent API. Kompatibilitetsförklaringen är bara ett filter och
		 * kostar ingenting utan API:et. Kakan registreras på plugins_loaded:
		 * API:et kan laddas efter det här pluginet (alfabetiskt) och startar
		 * själv på plugins_loaded prioritet 9.
		 */
		add_filter( 'wp_consent_api_registered_' . plugin_basename( defined( 'RELATIVT_FORM_FILE' ) ? RELATIVT_FORM_FILE : __FILE__ ), '__return_true' );
		add_action( 'plugins_loaded', [ $this, 'register_cookie_info' ] );

		// Verktyg → Exportera/Radera personuppgifter.
		add_filter( 'wp_privacy_personal_data_exporters', [ $this, 'register_privacy_exporter' ] );
		add_filter( 'wp_privacy_personal_data_erasers', [ $this, 'register_privacy_eraser' ] );
		add_filter( 'script_loader_tag', [ $this, 'turnstile_script_tag' ], 10, 2 );

		// Admin.
		add_action( 'pre_get_posts', [ $this, 'filter_entry_list' ] );
		add_action( 'add_meta_boxes', [ $this, 'add_meta_boxes' ] );
		add_action( 'admin_head', [ $this, 'admin_styles' ] );
		add_action( 'acf/save_post', [ $this, 'lock_field_keys' ], 5 );
		add_filter( 'acf/prepare_field/key=field_xf_f_cond_field', [ $this, 'populate_field_choices' ] );
		add_filter( 'acf/prepare_field/key=field_xf_r_field', [ $this, 'populate_field_choices' ] );
		add_filter( 'acf/prepare_field/key=field_xf_f_confirm', [ $this, 'populate_confirm_choices' ] );

		// Fångar felstavade mottagaradresser redan när kunden sparar, i stället
		// för som ett tyst misslyckat mail veckan efter.
		add_filter( 'acf/validate_value/key=field_xf_to', [ $this, 'validate_recipients' ], 10, 2 );
		add_filter( 'acf/validate_value/key=field_xf_r_email', [ $this, 'validate_recipients' ], 10, 2 );
		add_filter( 'acf/validate_value/key=field_xf_from_email', [ $this, 'validate_recipients' ], 10, 2 );
		add_filter( 'manage_' . self::CPT_FORM . '_posts_columns', [ $this, 'form_columns' ] );
		add_action( 'manage_' . self::CPT_FORM . '_posts_custom_column', [ $this, 'form_column' ], 10, 2 );
		add_filter( 'manage_' . self::CPT_ENTRY . '_posts_columns', [ $this, 'entry_columns' ] );
		add_action( 'manage_' . self::CPT_ENTRY . '_posts_custom_column', [ $this, 'entry_column' ], 10, 2 );
		add_action( 'restrict_manage_posts', [ $this, 'entry_filter_dropdown' ] );
		add_action( 'admin_post_relativt_form_export', [ $this, 'export_csv' ] );
		add_action( 'admin_notices', [ $this, 'mail_failure_notice' ] );
		add_action( 'admin_notices', [ $this, 'turnstile_notice' ] );
		add_action( 'admin_notices', [ $this, 'multistep_notice' ] );

		// Gallring.
		add_action( 'after_switch_theme', [ $this, 'schedule_cleanup' ] );
		add_action( 'init', [ $this, 'schedule_cleanup' ] );
		add_action( self::CRON_HOOK, [ $this, 'run_cleanup' ] );
	}

	/* ---------------------------------------------------------------------
	 * Stilmall och skript
	 *
	 * Ligger i pluginet, inte i temat. Det är hela poängen med att paketera
	 * motorn: filerna följer med installationen i stället för att behöva
	 * kopieras in i varje ny sajt.
	 * ------------------------------------------------------------------ */

	public function register_assets(): void {
		$url = defined( 'RELATIVT_FORM_URL' ) ? RELATIVT_FORM_URL : '';

		/*
		 * Versionen kommer från huvudfilens konstant – EN källa, inte en egen
		 * klasskonstant som kan glömmas vid release. Den cache-bustar CSS/JS:
		 * släpar den efter serveras gammal JS ur webbläsarcachen efter en
		 * uppdatering. release.yml vägrar tagga om konstanten inte stämmer.
		 */
		$version = defined( 'RELATIVT_FORM_VERSION' ) ? RELATIVT_FORM_VERSION : null;

		if ( apply_filters( 'relativt_form_enqueue_css', true ) ) {
			wp_register_style( 'relativt-formular', $url . 'assets/css/relativt-formular.css', [], $version );
		}
		wp_register_script( 'relativt-formular', $url . 'assets/js/relativt-formular.js', [], $version, true );

		/*
		 * Konfiguration till skriptet. Meddelandena delas med PHP-valideringen
		 * så att klient och server aldrig säger olika saker, och maxLinks
		 * speglar serverns länkspärr av samma skäl.
		 *
		 * Samtyckesverktyg, i prioritetsordning (JS väljer det första som
		 * finns): Relativt Cookie Consent, WP Consent API, den generella
		 * JS-kroken window.relativtFormConsent. Finns inget av dem skrivs
		 * kampanjkakan inte alls i läget auto.
		 *
		 * rccCookie skickas bara med när Relativt Cookie Consent är aktivt på
		 * sajten. Namnet på samtyckescookien är filtrerbart där, så JS kan inte
		 * gissa det – och att avgöra "finns samtyckesverktyget?" i PHP slipper
		 * kapplöpningen om vilken skriptfil som råkar köras först.
		 *
		 * wpConsentApi säger samma sak om WP Consent API. Dess skript köas med
		 * mycket hög prioritet och körs därför EFTER det här, så JS behöver
		 * veta att det ska vänta på wp_has_consent() i stället för att dra
		 * slutsatsen att inget samtyckesverktyg finns.
		 */
		$config = [
			'utmCookie'         => (string) apply_filters( 'relativt_form_utm_cookie', 'auto' ),
			'consentCategories' => $this->consent_categories_for_js(),
			'maxLinks'          => (int) apply_filters( 'relativt_form_max_links', self::MAX_LINKS ),
			'messages'          => $this->messages(),
		];

		/*
		 * Sidans språk (1.15.0). JS skickar det med /token och /submit, så
		 * att ett fel från servern kommer på samma språk som sidan – REST-
		 * anropet vet annars inte vilken språkversion besökaren står på.
		 * Med Polylang är det språkkoden (sv, en), annars WordPress locale.
		 */
		$lang = Relativt_Form_I18n::current();
		if ( '' !== $lang ) {
			$config['lang'] = $lang;
		}

		if ( defined( 'RCC_VERSION' ) ) {
			$config['rccCookie'] = function_exists( 'rcc_cookie_name' )
				? (string) rcc_cookie_name()
				: 'relativt_cookie_consent';

			/*
			 * Samtyckesversionen (cookie-pluginet 1.1.0+). JS frågar i första
			 * hand window.rcc.getConsent(), som själv bortser från ett
			 * samtycke med äldre version. Versionen här behövs bara om
			 * cookie-pluginets skript aldrig körs och samtyckeskakan måste
			 * läsas direkt – utan den räknas kakan inte som samtycke alls.
			 */
			if ( function_exists( 'rcc_get_settings' ) ) {
				$rcc = rcc_get_settings();
				$config['rccConsentVersion'] = max( 1, (int) ( is_array( $rcc ) ? ( $rcc['consent_version'] ?? 1 ) : 1 ) );
			}
		}

		if ( function_exists( 'wp_has_consent' ) ) {
			$config['wpConsentApi'] = true;
		}

		wp_add_inline_script(
			'relativt-formular',
			'window.relativtFormConfig = ' . wp_json_encode( $config ) . ';',
			'before'
		);

		/*
		 * Standard är att ladda överallt. Renderas formuläret i en modal som
		 * byggs i sidfoten – vilket är fallet i de flesta sidbyggare – hinner
		 * en villkorlig laddning inte med, och stilmallen skulle då hamna
		 * efter sidan ritats. Sajter som vet att formuläret bara finns i
		 * innehållet kan filtrera till false och spara två anrop.
		 */
		if ( apply_filters( 'relativt_form_always_enqueue', true ) ) {
			$this->enqueue_assets();
		}
	}

	/**
	 * Kampanjkakans samtyckeskategorier efter filtret.
	 *
	 * Filtret får ändra en del i taget; en nyckel som saknas eller inte är en
	 * lista behåller standardvärdet. En TOM lista är ett giltigt val och
	 * betyder att den delen aldrig sparas i kakan (den lever då bara i
	 * minnet på sidan, som utan samtycke).
	 *
	 * @return array{attribution: list<string>, click_ids: list<string>}
	 */
	public function consent_categories(): array {
		$filtered = apply_filters( 'relativt_form_consent_categories', self::CONSENT_CATEGORIES );
		$out      = self::CONSENT_CATEGORIES;

		foreach ( array_keys( self::CONSENT_CATEGORIES ) as $part ) {
			if ( ! is_array( $filtered ) || ! is_array( $filtered[ $part ] ?? null ) ) {
				continue;
			}
			$clean = [];
			foreach ( $filtered[ $part ] as $category ) {
				// Samma teckenmängd som sanitize_key – statistics-anonymous ska gå igenom.
				$category = is_string( $category ) ? preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $category ) ) : '';
				if ( '' !== $category && ! in_array( $category, $clean, true ) ) {
					$clean[] = $category;
				}
			}
			$out[ $part ] = $clean;
		}

		return $out;
	}

	/** Samma kategorier med JS-nycklar (camelCase, som resten av konfigurationen). */
	private function consent_categories_for_js(): array {
		$c = $this->consent_categories();
		return [
			'attribution' => $c['attribution'],
			'clickIds'    => $c['click_ids'],
		];
	}

	/**
	 * Registrerar kampanjkakan i WP Consent API, så att samtyckesverktyg som
	 * bygger cookie-deklarationen därifrån listar den. Kategorin är den
	 * första i attributionslistan – den lägsta nivå där kakan alls kan
	 * skrivas. Att klick-id kräver mer står i beskrivningen.
	 */
	public function register_cookie_info(): void {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}

		$categories = $this->consent_categories();
		$category   = $categories['attribution'][0] ?? ( $categories['click_ids'][0] ?? 'marketing' );
		$click      = $categories['click_ids'] ? implode( ' eller ', $categories['click_ids'] ) : '';

		wp_add_cookie_info(
			self::SOURCE_COOKIE,
			'Relativt Formulär',
			$category,
			'90 dagar',
			'Kommer ihåg vilken kampanj besökaren kom ifrån (UTM-parametrar, landningssida och hänvisande sida), så att ett formulärinskick kan kopplas till kampanjen.'
				. ( '' !== $click ? sprintf( ' Annonsklick-id (gclid, fbclid) sparas bara med samtycke till %s.', $click ) : ' Annonsklick-id (gclid, fbclid) sparas aldrig.' ),
			'Kampanjparametrar, landningssida och hänvisande sida'
		);
	}

	/** Idempotent – anropas även från shortcoden, för villkorlig laddning. */
	public function enqueue_assets(): void {
		if ( apply_filters( 'relativt_form_enqueue_css', true ) ) {
			wp_enqueue_style( 'relativt-formular' );
		}
		wp_enqueue_script( 'relativt-formular' );
	}

	/** Filtrerar inskickslistan i wp-admin på valt formulär och/eller mailstatus. */
	public function filter_entry_list( $query ): void {
		if ( ! is_admin() || ! method_exists( $query, 'is_main_query' ) || ! $query->is_main_query() ) {
			return;
		}
		if ( ( $query->get( 'post_type' ) ?: '' ) !== self::CPT_ENTRY ) {
			return;
		}

		$meta    = [];
		$form_id = (int) ( $_GET['xf_form'] ?? 0 );
		if ( $form_id ) {
			$meta[] = [ 'key' => '_xf_form_id', 'value' => $form_id ];
		}
		// Notisen om misslyckade mail länkar hit.
		if ( 'failed' === (string) ( $_GET['xf_mail'] ?? '' ) ) {
			$meta[] = [ 'key' => '_xf_mail_ok', 'value' => '0' ];
		}
		if ( $meta ) {
			$query->set( 'meta_query', $meta );
		}
	}

	/**
	 * Motorns besökartexter på originalspråket, före översättning och filter.
	 * Det är de här texterna som registreras för översättning (1.15.0).
	 *
	 * @return array<string,string>
	 */
	public static function message_defaults(): array {
		return [
			'required' => 'Fyll i detta fält.',
			'email'    => 'Kontrollera e-postadressen.',
			'tel'      => 'Ange ett giltigt telefonnummer, t.ex. 070-123 45 67.',
			'phone_country' => 'Land och landsnummer',
			'number'   => 'Ange ett nummer.',
			'date'     => 'Kontrollera datumet.',
			'url'      => 'Ange en giltig webbadress, t.ex. https://exempel.se.',
			'confirm'  => 'Stämmer inte överens. Kontrollera att du skrivit likadant båda gångerna.',
			'choice'   => 'Ogiltigt val.',
			'links'    => 'Meddelandet innehåller för många länkar.',
			'consent'  => 'Du behöver godkänna villkoren.',
			'toofast'  => 'Det gick lite för snabbt. Vänta en sekund och försök igen.',
			'nonce'    => 'Sessionen har gått ut. Ladda om sidan och försök igen.',
			'rate'     => 'Du har skickat flera meddelanden på kort tid. Vänta en stund och försök igen.',
			'generic'  => 'Något gick fel. Försök igen om en liten stund.',
			'turnstile' => 'Säkerhetskontrollen är inte klar. Vänta en sekund och försök igen.',
		];
	}

	/**
	 * Besökartexter som bara servern använder (1.16.0). De går genom samma
	 * översättning och samma filter som texterna ovan, men skickas inte med i
	 * skriptets konfiguration eller i GET /form: JS visar dem bara som de
	 * kommer i serverns 422-svar. Därför är konfigurationen – och därmed
	 * sidans markup – oförändrad för alla befintliga formulär.
	 *
	 * @return array<string,string>
	 */
	public static function server_message_defaults(): array {
		return [
			'choice_disabled' => 'Alternativet går inte längre att välja.',
		];
	}

	/**
	 * Alla besökartexter som motorn kan behöva säga, på ett ställe. Samma
	 * lista skickas till JS via relativtFormConfig, så klient och server
	 * använder ordagrant samma formuleringar.
	 *
	 * Ordningen (1.15.0): originaltexten → översättningen i Polylang, om
	 * Polylang finns → filtret relativt_form_messages. Filtret körs sist och
	 * vinner därför alltid. Det får språket och formulärets id som andra och
	 * tredje argument; en callback som bara tar emot listan fungerar som
	 * förut.
	 *
	 * @param int $form_id Formuläret texterna gäller, eller 0 för texterna
	 *                     som delas av alla formulär på sidan (skriptets
	 *                     konfiguration).
	 * @return array<string,string>
	 */
	public function messages( int $form_id = 0 ): array {
		return array_diff_key( $this->all_messages( $form_id ), self::server_message_defaults() );
	}

	/**
	 * Som messages(), men även med texterna som bara servern använder
	 * (1.16.0). Filtret relativt_form_messages får alltid hela listan, så att
	 * en översättning i filtret når även de texterna.
	 *
	 * @return array<string,string>
	 */
	private function all_messages( int $form_id = 0 ): array {
		$defaults   = self::message_defaults() + self::server_message_defaults();
		$translated = array_map( [ 'Relativt_Form_I18n', 't' ], $defaults );

		/**
		 * Byt ut motorns besökartexter.
		 *
		 * @param array<string,string> $messages Texterna, översatta av Polylang om det finns.
		 * @param string               $lang     Aktuellt språk: Polylangs språkkod (sv, en)
		 *                                       eller WordPress locale (sv_SE). 1.15.0.
		 * @param int                  $form_id  Formulärets id, 0 för sidans gemensamma texter. 1.15.0.
		 */
		$filtered = apply_filters( 'relativt_form_messages', $translated, Relativt_Form_I18n::current(), $form_id );

		// Bara kända nycklar, och alltid strängar – ett halvtrasigt filter ska
		// inte kunna tysta ett felmeddelande.
		$out = $translated;
		foreach ( is_array( $filtered ) ? $filtered : [] as $key => $text ) {
			if ( isset( $defaults[ $key ] ) && is_string( $text ) && '' !== $text ) {
				$out[ $key ] = $text;
			}
		}
		return $out;
	}

	/**
	 * Mallen för "Steg 2 av 4": originalet → Polylang → filtret
	 * relativt_form_step_counter, som alltså vinner.
	 */
	private function step_counter( int $form_id ): string {
		return (string) apply_filters( 'relativt_form_step_counter', Relativt_Form_I18n::t( Relativt_Form_I18n::STEP_COUNTER ), $form_id );
	}

	/**
	 * Kör $callback på det språk ett REST-anrop bad om och återställer sedan
	 * språket – även om $callback kastar. Ett ogiltigt eller saknat värde
	 * växlar ingenting, och anropet beter sig då som före 1.15.0.
	 *
	 * @param mixed $raw Språkuppgiften som den kom i anropet.
	 * @return mixed Det $callback returnerar.
	 */
	private function in_language( $raw, callable $callback ) {
		$switched = Relativt_Form_I18n::switch_to( Relativt_Form_I18n::validate( $raw ) );

		try {
			return $callback();
		} finally {
			if ( $switched ) {
				Relativt_Form_I18n::restore();
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Posttyper
	 * ------------------------------------------------------------------ */

	public function register_post_types(): void {
		register_post_type(
			self::CPT_FORM,
			[
				'labels'       => [
					'name'          => 'Formulär',
					'singular_name' => 'Formulär',
					'add_new_item'  => 'Nytt formulär',
					'edit_item'     => 'Redigera formulär',
					'menu_name'     => 'Formulär',
				],
				'public'       => false,
				'show_ui'      => true,
				'show_in_menu' => true,
				'menu_icon'    => 'dashicons-feedback',
				'menu_position'=> 26,
				'supports'     => [ 'title' ],
				/*
				 * map_meta_cap MÅSTE vara true tillsammans med capability_type.
				 * Utan den mappas aldrig meta-cap:en (edit_page, delete_page) om
				 * till de riktiga rättigheterna, och då syns menyn men varje
				 * försök att öppna ett formulär svarar "du har inte behörighet".
				 */
				'capability_type' => 'page',
				'map_meta_cap'    => true,
			]
		);

		register_post_type(
			self::CPT_ENTRY,
			[
				'labels'        => [
					'name'          => 'Inskick',
					'singular_name' => 'Inskick',
					'edit_item'     => 'Inskick',
					'menu_name'     => 'Inskick',
				],
				'public'        => false,
				'show_ui'       => true,
				'show_in_menu'  => 'edit.php?post_type=' . self::CPT_FORM,
				'supports'      => [ 'title' ],
				'capability_type' => 'page',
				'capabilities'  => [ 'create_posts' => 'do_not_allow' ],
				'map_meta_cap'  => true,
			]
		);
	}

	/* ---------------------------------------------------------------------
	 * ACF-fältgrupper
	 * ------------------------------------------------------------------ */

	/** Fälttypernas svenska namn. Delas av byggaren och fältkartan. */
	public static function field_type_labels(): array {
		return [
			'text'       => 'Text',
			'email'      => 'E-post',
			'tel'        => 'Telefon',
			'url'        => 'URL',
			'number'     => 'Nummer',
			'date'       => 'Datum',
			'confirm'    => 'Bekräftelse (upprepa fält)',
			'textarea'   => 'Textruta',
			'select'     => 'Rullista',
			'buttons'    => 'Val-knappar',
			'radio'      => 'Radioknappar',
			'checkboxes' => 'Flerval',
			'checkbox'   => 'Kryssruta',
			'hidden'     => 'Dolt fält',
			'heading'    => 'Rubrik / avdelare',
			'step'       => 'Nytt steg (flerstegsformulär)',
		];
	}

	/** Fältgrupperna som register_fields() lägger till. */
	public const FIELD_GROUPS = [ 'group_xf_fields', 'group_xf_settings' ];

	/**
	 * Tar bort formulärets fältgrupper ur acf_get_field_groups() utom där
	 * ACF behöver dem: på formulärens egna skärmar i wp-admin och i ACF:s
	 * AJAX-anrop (skärmkontroll, validering, fältsökningar).
	 *
	 * Fälten finns kvar. get_field() slår upp dem via fältnyckeln, inte via
	 * grupplistan, så rendering, inskick, export och import påverkas inte.
	 *
	 * @param mixed $groups
	 * @return mixed
	 */
	public function scope_field_groups( $groups ) {
		if ( ! is_array( $groups ) || $this->needs_field_groups() ) {
			return $groups;
		}

		return array_values( array_filter(
			$groups,
			static fn( $group ) => ! in_array( is_array( $group ) ? ( $group['key'] ?? '' ) : '', self::FIELD_GROUPS, true )
		) );
	}

	private function needs_field_groups(): bool {
		if ( ! is_admin() ) {
			return false; // Frontend, sidbyggare, REST, cron.
		}
		if ( wp_doing_ajax() ) {
			$action = $_REQUEST['action'] ?? ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- läses bara, jämförs mot ett prefix.
			return is_string( $action ) && str_starts_with( $action, 'acf/' );
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		// Före skärmen är satt vet vi inte var vi är, så då lämnas listan orörd.
		return null === $screen || self::CPT_FORM === ( $screen->post_type ?? '' );
	}

	public function register_fields(): void {
		if ( ! function_exists( 'acf_add_local_field_group' ) ) {
			return;
		}

		$location = [ [ [ 'param' => 'post_type', 'operator' => '==', 'value' => self::CPT_FORM ] ] ];

		/* -- Fältbyggaren ------------------------------------------------ */
		acf_add_local_field_group( [
			'key'      => 'group_xf_fields',
			'title'    => 'Fält',
			'location' => $location,
			'menu_order' => 0,
			'fields'   => [
				[
					'key'          => 'field_xf_fields',
					'label'        => '',
					'name'         => 'xf_fields',
					'type'         => 'repeater',
					'layout'       => 'block',
					'button_label' => 'Lägg till fält',
					// Raderna fälls ihop till sin etikett, så hela formuläret
					// syns som en lista i stället för en vägg av inmatningsfält.
					'collapsed'    => 'field_xf_f_label',
					'sub_fields'   => [
						[
							'key'     => 'field_xf_f_type',
							'label'   => 'Typ',
							'name'    => 'type',
							'type'    => 'select',
							'required'=> 1,
							'default_value' => 'text',
							'wrapper' => [ 'width' => '30' ],
							'choices' => self::field_type_labels(),
						],
						[
							'key'      => 'field_xf_f_label',
							'label'    => 'Etikett',
							'name'     => 'label',
							'type'     => 'text',
							'required' => 1,
							'wrapper'  => [ 'width' => '70' ],
						],
						/*
						 * Etikett-TEXTEN krävs ändå (ovan) – den används för fältets
						 * nyckel, radrubriken i byggaren och väljarna för villkor och
						 * mottagarregler. Det här styr bara om den visas på sajten.
						 * Avstängd etikett tas INTE bort ur markupen, bara ur syn –
						 * annars tappar fältet sitt tillgängliga namn för
						 * skärmläsare. Se render_field().
						 */
						[
							'key'               => 'field_xf_f_show_label',
							'label'             => 'Visa etikett',
							'name'              => 'show_label',
							'type'              => 'true_false',
							'ui'                => 1,
							'default_value'     => 1,
							'wrapper'           => [ 'width' => '30' ],
							'instructions'      => 'Etiketten läses ändå upp för skärmläsare när den är avstängd.',
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'heading' ],
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'step' ],
							] ],
						],
						/*
						 * Nyckeln döljs med CSS men MÅSTE ligga kvar i DOM:en.
						 * Tas fältet bort helt skickas det inte med i POST, och
						 * då genererar lock_field_keys() en ny nyckel utifrån
						 * etiketten vid varje sparning – döper kunden om ett
						 * fält tappar alla gamla inskick sina värden.
						 * Nyckeln syns i stället i fältkartan i sidokolumnen.
						 */
						[
							'key'      => 'field_xf_f_key',
							'label'    => 'Nyckel',
							'name'     => 'key',
							'type'     => 'text',
							'readonly' => 1,
							'wrapper'  => [ 'class' => 'xf-hidden-key' ],
						],
						/*
						 * 1.14.0. Förklaring för typen Nytt steg. Ett ACF-
						 * meddelande sparar inget värde och följer därför
						 * inte med i export eller inskick.
						 */
						[
							'key'               => 'field_xf_f_step_note',
							'label'             => '',
							'name'              => '',
							'type'              => 'message',
							'message'           => 'Fälten under den här raden hamnar i ett nytt steg. Etiketten blir stegets rubrik och hjälptexten en ingress under den. Ett villkor nedan hoppar över hela steget. Kräver att Flerstegsformulär är påslaget under Inställningar → Steg – annars visas raden som en vanlig rubrik.',
							'new_lines'         => '',
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'step' ],
							] ],
						],
						/*
						 * 1.13.0. Bekräftelsefältet får typ, tangentbord, autofyll,
						 * landsväljare och "obligatoriskt" från fältet det upprepar,
						 * och sparas aldrig – se get_fields() och validate().
						 */
						[
							'key'               => 'field_xf_f_confirm',
							'label'             => 'Ska stämma med',
							'name'              => 'confirm',
							'type'              => 'select',
							'allow_null'        => 1,
							'ui'                => 1,
							'choices'           => [],
							'instructions'      => 'Fältet besökaren skriver samma sak i, t.ex. E-post. Bekräftelsen får samma typ som det och sparas inte. Är fältet nytt: spara formuläret först, så finns det i listan.',
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'confirm' ],
							] ],
						],
						[
							'key'     => 'field_xf_f_placeholder',
							'label'   => 'Platshållare',
							'name'    => 'placeholder',
							'type'    => 'text',
							'wrapper' => [ 'width' => '50' ],
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'heading' ],
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'step' ],
							] ],
						],
						/*
						 * Hjälptexten fanns i renderaren redan i 1.0 men saknade
						 * sitt byggarfält. Under fältet på sajten; under
						 * rubriken för typen Rubrik / avdelare.
						 */
						[
							'key'          => 'field_xf_f_help',
							'label'        => 'Hjälptext',
							'name'         => 'help',
							'type'         => 'text',
							'wrapper'      => [ 'width' => '50' ],
							'instructions' => 'Valfri. Visas i mindre stil under fältet.',
						],
						[
							'key'          => 'field_xf_f_choices',
							'label'        => 'Alternativ',
							'name'         => 'choices',
							'type'         => 'textarea',
							'rows'         => 4,
							'instructions' => 'Ett alternativ per rad. Skriv "varde : Etikett" om värdet i mailet ska skilja sig från texten besökaren ser.',
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'select' ],
							], [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'buttons' ],
							], [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'radio' ],
							], [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'checkboxes' ],
							] ],
						],
						[
							'key'     => 'field_xf_f_default',
							'label'   => 'Förvalt värde',
							'name'    => 'default',
							'type'    => 'text',
							'wrapper' => [ 'width' => '34' ],
							// Ett förifyllt bekräftelsefält bekräftar ingenting.
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'confirm' ],
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'step' ],
							] ],
						],
						[
							'key'     => 'field_xf_f_required',
							'label'   => 'Obligatoriskt',
							'name'    => 'required',
							'type'    => 'true_false',
							'ui'      => 1,
							'wrapper' => [ 'width' => '33' ],
							// Bekräftelsen är obligatorisk när fältet den upprepar är det.
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'confirm' ],
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'step' ],
							] ],
						],
						[
							'key'     => 'field_xf_f_width',
							'label'   => 'Bredd',
							'name'    => 'width',
							'type'    => 'select',
							'default_value' => 'full',
							'wrapper' => [ 'width' => '33' ],
							'choices' => [ 'full' => 'Hel bredd', 'half' => 'Halv bredd (1/2)', 'third' => 'Tredjedels bredd (1/3)' ],
							// Ett steg är alltid hela formulärets bredd.
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'step' ],
							] ],
						],
						/*
						 * 1.12.0. Telefonfält med landsväljare: rullista med flagga
						 * och landsnummer framför numret. Av som standard – då är
						 * fältet ett vanligt telefonfält, precis som förut.
						 */
						[
							'key'               => 'field_xf_f_phone_country',
							'label'             => 'Landsväljare',
							'name'              => 'phone_country',
							'type'              => 'true_false',
							'ui'                => 1,
							'default_value'     => 0,
							'wrapper'           => [ 'width' => '50' ],
							'instructions'      => 'Visar en rullista med flagga och landsnummer framför numret. Av = ett vanligt telefonfält.',
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'tel' ],
							] ],
						],
						[
							'key'               => 'field_xf_f_phone_default',
							'label'             => 'Förvalt land',
							'name'              => 'phone_default',
							'type'              => 'select',
							'default_value'     => 'SE',
							'wrapper'           => [ 'width' => '50' ],
							'choices'           => self::phone_country_choices(),
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => 'tel' ],
								[ 'field' => 'field_xf_f_phone_country', 'operator' => '==', 'value' => '1' ],
							] ],
						],
						/*
						 * 1.8.0. Webbläsarens ifyllnadshjälp – och WCAG 1.3.5,
						 * som kräver att fält för besökarens egna uppgifter
						 * talar om vad de gäller. Automatiskt räcker för de
						 * flesta formulär; se autocomplete_for().
						 */
						[
							'key'               => 'field_xf_f_autocomplete',
							'label'             => 'Autofyll',
							'name'              => 'autocomplete',
							'type'              => 'select',
							'default_value'     => '',
							'wrapper'           => [ 'width' => '50' ],
							'instructions'      => 'Vilken uppgift om besökaren fältet gäller. Automatiskt känner igen e-post, telefon och webbadress samt vanliga fältnamn som Namn och Företag.',
							'choices'           => [ '' => 'Automatiskt', 'off' => 'Inget (inte en uppgift om besökaren)' ] + self::AUTOCOMPLETE,
							'conditional_logic' => array_map(
								static fn( $t ) => [ [ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => $t ] ],
								[ 'text', 'email', 'tel', 'url' ]
							),
						],
						/*
						 * 1.6.0. Valfritt per fält, av som standard. Visas bara
						 * för typerna i STATS_TYPES – get_fields() kontrollerar
						 * typen igen, så ett fält som byter typ efteråt inte
						 * börjar räknas av misstag.
						 */
						[
							'key'               => 'field_xf_f_stats',
							'label'             => 'Visa i statistiken',
							'name'              => 'stats',
							'type'              => 'true_false',
							'ui'                => 1,
							'default_value'     => 0,
							'instructions'      => 'Fördelningen av svaren visas under Formulär → Statistik.',
							'conditional_logic' => array_map(
								static fn( $t ) => [ [ 'field' => 'field_xf_f_type', 'operator' => '==', 'value' => $t ] ],
								self::STATS_TYPES
							),
						],
						[
							'key'          => 'field_xf_f_cond_field',
							'label'        => 'Visa endast om',
							'name'         => 'cond_field',
							'type'         => 'select',
							'allow_null'   => 1,
							'ui'           => 1,
							'wrapper'      => [ 'width' => '50' ],
							'instructions' => 'Lämna tomt för att alltid visa fältet.',
							'choices'      => [],
						],
						[
							'key'     => 'field_xf_f_cond_value',
							'label'   => 'har värdet',
							'name'    => 'cond_value',
							'type'    => 'text',
							'wrapper' => [ 'width' => '50' ],
							'conditional_logic' => [ [
								[ 'field' => 'field_xf_f_cond_field', 'operator' => '!=empty' ],
							] ],
						],
					],
				],
			],
		] );

		/* -- Inställningar ----------------------------------------------- */
		acf_add_local_field_group( [
			'key'        => 'group_xf_settings',
			'title'      => 'Inställningar',
			'location'   => $location,
			'menu_order' => 1,
			'fields'     => [
				[
					'key'     => 'field_xf_tab_mail',
					'label'   => 'Mottagare',
					'type'    => 'tab',
				],
				[
					'key'          => 'field_xf_to',
					'label'        => 'Standardmottagare',
					'name'         => 'xf_to',
					'type'         => 'text',
					'required'     => 1,
					'default_value'=> get_option( 'admin_email' ),
					'instructions' => 'Hit går inskicket om ingen regel nedan matchar. Flera adresser separeras med komma.',
				],
				[
					'key'          => 'field_xf_subject',
					'label'        => 'Ämnesrad',
					'name'         => 'xf_subject',
					'type'         => 'text',
					'default_value'=> 'Nytt meddelande från webbplatsen',
					'instructions' => 'Du kan använda fältnycklar inom klammer, t.ex. Nytt meddelande från {namn}.',
				],
				[
					'key'          => 'field_xf_rules',
					'label'        => 'Regler',
					'name'         => 'xf_rules',
					'type'         => 'repeater',
					'layout'       => 'table',
					'button_label' => 'Lägg till regel',
					'instructions' => 'Första regel som matchar vinner. Matchar ingen används standardmottagaren.',
					'sub_fields'   => [
						[
							'key'        => 'field_xf_r_field',
							'label'      => 'Om fältet',
							'name'       => 'field',
							'type'       => 'select',
							'allow_null' => 1,
							'ui'         => 1,
							'choices'    => [],
						],
						[ 'key' => 'field_xf_r_value', 'label' => 'har värdet', 'name' => 'value', 'type' => 'text' ],
						[ 'key' => 'field_xf_r_email', 'label' => 'skicka till', 'name' => 'email', 'type' => 'text' ],
						[ 'key' => 'field_xf_r_subject', 'label' => 'med ämnesrad', 'name' => 'subject', 'type' => 'text' ],
					],
				],
				[
					'key'          => 'field_xf_from_name',
					'label'        => 'Från-namn',
					'name'         => 'xf_from_name',
					'type'         => 'text',
					'default_value'=> get_bloginfo( 'name' ),
					'wrapper'      => [ 'width' => '50' ],
				],
				[
					'key'          => 'field_xf_from_email',
					'label'        => 'Från-adress',
					'name'         => 'xf_from_email',
					'type'         => 'text',
					'wrapper'      => [ 'width' => '50' ],
					'instructions' => 'Måste ligga på webbplatsens egen domän. Aldrig besökarens adress – då studsar mailet. Svara-till sätts automatiskt till besökaren.',
				],

				[ 'key' => 'field_xf_tab_texts', 'label' => 'Texter', 'type' => 'tab' ],
				[
					'key'          => 'field_xf_submit_text',
					'label'        => 'Knapptext',
					'name'         => 'xf_submit_text',
					'type'         => 'text',
					'default_value'=> 'Skicka',
					'wrapper'      => [ 'width' => '50' ],
				],
				[
					'key'          => 'field_xf_sending_text',
					'label'        => 'Text under sändning',
					'name'         => 'xf_sending_text',
					'type'         => 'text',
					'default_value'=> 'Skickar…',
					'wrapper'      => [ 'width' => '50' ],
				],
				[
					'key'           => self::ICON_FIELD_KEY,
					'label'         => 'Ikon i knappen',
					'name'          => 'xf_submit_icon',
					'type'          => 'radio',
					'layout'        => 'horizontal',
					'allow_null'    => 0,
					'other_choice'  => 0,
					'return_format' => 'value',
					'choices'       => Relativt_Form_Icons::choices(),
					'default_value' => Relativt_Form_Icons::STANDARD,
					'instructions'  => 'Visas efter knapptexten. Välj "Ingen ikon" för en knapp med bara text. Färg och storlek styrs av sajtens CSS (--xf-icon-size).',
				],
				[
					'key'   => 'field_xf_consent',
					'label' => 'Samtyckestext',
					'name'  => 'xf_consent',
					'type'  => 'wysiwyg',
					'media_upload' => 0,
					'toolbar'      => 'basic',
					'instructions' => 'Visas under knappen. Länka till integritetspolicyn här.',
				],
				[
					'key'          => 'field_xf_consent_box',
					'label'        => 'Kräv ikryssad ruta',
					'name'         => 'xf_consent_box',
					'type'         => 'true_false',
					'ui'           => 1,
					'instructions' => 'Av som standard. Slå på om ni vill ha ett aktivt samtycke istället för texten ovan.',
				],
				[
					'key'          => 'field_xf_thanks_title',
					'label'        => 'Tack-rubrik',
					'name'         => 'xf_thanks_title',
					'type'         => 'text',
					'default_value'=> 'Tack för ditt meddelande!',
				],
				[
					'key'          => 'field_xf_thanks_text',
					'label'        => 'Tack-text',
					'name'         => 'xf_thanks_text',
					'type'         => 'textarea',
					'rows'         => 3,
					'default_value'=> 'Vi återkommer till dig så snart vi kan.',
				],
				[
					'key'          => 'field_xf_redirect',
					'label'        => 'Tack-sida (URL)',
					'name'         => 'xf_redirect',
					'type'         => 'text',
					'instructions' => 'Fylls den i skickas besökaren hit efter lyckat inskick, i stället för att tack-rutan visas. Skriv en sökväg (/tack/) eller fullständig adress. Bra som mål för konverteringsspårning.',
				],
				[
					'key'          => 'field_xf_error_text',
					'label'        => 'Felmeddelande',
					'name'         => 'xf_error_text',
					'type'         => 'text',
					'default_value'=> 'Något gick fel. Försök igen, eller mejla oss direkt.',
				],

				/*
				 * 1.14.0. Flerstegsformulär. Av som standard – inget formulär
				 * blir flerstegs utan att någon aktivt slår på det, och alla
				 * steginställningar nedan syns bara när det är påslaget.
				 */
				[ 'key' => 'field_xf_tab_steps', 'label' => 'Steg', 'type' => 'tab' ],
				[
					'key'           => 'field_xf_multistep',
					'label'         => 'Flerstegsformulär',
					'name'          => 'xf_multistep',
					'type'          => 'true_false',
					'ui'            => 1,
					'default_value' => 0,
					'instructions'  => 'Delar formuläret i steg vid varje rad av typen "Nytt steg" i fältlistan. Varje steg kontrolleras innan besökaren går vidare. Av = ett vanligt formulär; stegraderna visas då som rubriker.',
				],
				[
					'key'               => 'field_xf_step_first_title',
					'label'             => 'Rubrik för första steget',
					'name'              => 'xf_step_first_title',
					'type'              => 'text',
					'instructions'      => 'Valfri. Fälten före den första "Nytt steg"-raden är steg 1 – de övriga stegen får sin rubrik från sin rad.',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_step_indicator',
					'label'             => 'Stegindikator',
					'name'              => 'xf_step_indicator',
					'type'              => 'select',
					'choices'           => self::STEP_INDICATORS,
					'default_value'     => 'bar',
					'wrapper'           => [ 'width' => '50' ],
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_step_animation',
					'label'             => 'Animation mellan stegen',
					'name'              => 'xf_step_animation',
					'type'              => 'select',
					'choices'           => self::STEP_ANIMATIONS,
					'default_value'     => 'slide',
					'wrapper'           => [ 'width' => '50' ],
					'instructions'      => 'Tid och avstånd styrs av sajtens CSS (--xf-step-duration, --xf-step-distance). Stängs av automatiskt för besökare som valt minskad rörelse.',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_step_next_text',
					'label'             => 'Text på Nästa-knappen',
					'name'              => 'xf_step_next_text',
					'type'              => 'text',
					'default_value'     => 'Nästa',
					'wrapper'           => [ 'width' => '50' ],
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_step_prev_text',
					'label'             => 'Text på Tillbaka-knappen',
					'name'              => 'xf_step_prev_text',
					'type'              => 'text',
					'default_value'     => 'Tillbaka',
					'wrapper'           => [ 'width' => '50' ],
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => self::NEXT_ICON_FIELD_KEY,
					'label'             => 'Ikon i Nästa-knappen',
					'name'              => 'xf_step_next_icon',
					'type'              => 'radio',
					'layout'            => 'horizontal',
					'allow_null'        => 0,
					'other_choice'      => 0,
					'return_format'     => 'value',
					'choices'           => Relativt_Form_Icons::choices(),
					'default_value'     => Relativt_Form_Icons::STANDARD,
					'instructions'      => 'Visas efter texten, som i skicka-knappen.',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => self::PREV_ICON_FIELD_KEY,
					'label'             => 'Ikon i Tillbaka-knappen',
					'name'              => 'xf_step_prev_icon',
					'type'              => 'radio',
					'layout'            => 'horizontal',
					'allow_null'        => 0,
					'other_choice'      => 0,
					'return_format'     => 'value',
					'choices'           => Relativt_Form_Icons::choices(),
					'default_value'     => Relativt_Form_Icons::STANDARD_LEFT,
					'instructions'      => 'Visas före texten.',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_multistep', 'operator' => '==', 'value' => '1' ] ] ],
				],

				[ 'key' => 'field_xf_tab_data', 'label' => 'Lagring', 'type' => 'tab' ],
				[
					'key'          => 'field_xf_store',
					'label'        => 'Spara inskick i WordPress',
					'name'         => 'xf_store',
					'type'         => 'true_false',
					'ui'           => 1,
					'default_value'=> 1,
					'instructions' => 'Säkerhetsnät om ett mail skulle studsa.',
				],
				[
					'key'          => 'field_xf_retention',
					'label'        => 'Radera inskick efter (dagar)',
					'name'         => 'xf_retention',
					'type'         => 'number',
					'default_value'=> self::DEFAULT_RETENTION,
					'min'          => 0,
					'instructions' => '0 = radera aldrig. Gallringen körs en gång per dygn.',
				],
				[
					'key'          => 'field_xf_log_ip',
					'label'        => 'Spara IP-adress',
					'name'         => 'xf_log_ip',
					'type'         => 'true_false',
					'ui'           => 1,
					'default_value'=> 0,
					'instructions' => 'IP-adress är en personuppgift. Av som standard – slå bara på om ni behöver den, t.ex. för att utreda missbruk. Frekvensspärren mot spam fungerar ändå.',
				],
				[
					'key'          => 'field_xf_post_context',
					'label'        => 'Koppla inskicket till sidan',
					'name'         => 'xf_post_context',
					'type'         => 'true_false',
					'ui'           => 1,
					'default_value'=> 0,
					'instructions' => 'Sidans titel och post-ID följer med i mailet, det sparade inskicket och CSV-exporten, och sajtens egen kod får veta vilken sida formuläret skickades från. Krävs för alternativ som skiljer sig mellan sidor (filtret relativt_form_field_choices). Töm sidcachen efter att du slagit på det.',
				],
				/*
				 * Cookie-samtycket (1.18.0). Av som standard, och visas bara när
				 * Relativt Cookie Consent är aktivt – utan det finns inget att läsa.
				 */
				...( defined( 'RCC_VERSION' ) ? [
					[
						'key'          => 'field_xf_cookie_consent',
						'label'        => 'Spara besökarens cookie-samtycke',
						'name'         => 'xf_cookie_consent',
						'type'         => 'true_false',
						'ui'           => 1,
						'default_value'=> 0,
						'instructions' => 'Vad besökaren valt i cookie-rutan (Relativt Cookie Consent) när formuläret skickades – statistik och marknadsföring, var för sig godkänt, nekat eller inget val. Syns i inskicket och som två kolumner sist i CSV-exporten, inte i mailet. Kräver att inskick sparas.',
					],
				] : [] ),

				[ 'key' => 'field_xf_tab_protect', 'label' => 'Skydd', 'type' => 'tab' ],
				[
					'key'           => 'field_xf_turnstile',
					'label'         => 'Kräv Turnstile',
					'name'          => 'xf_turnstile',
					'type'          => 'true_false',
					'ui'            => 1,
					'default_value' => 0,
					'instructions'  => 'Cloudflare Turnstile som extra spamskydd, utöver honungsfällan och tidsspärren. Nycklarna sätts under Formulär → Standardvärden eller i wp-config.php. Saknas de skickas formuläret som vanligt, utan Turnstile.',
				],

				// Webhook (1.17.0). Av som standard. Se Relativt_Form_Webhook.
				[ 'key' => 'field_xf_tab_webhook', 'label' => 'Webhook', 'type' => 'tab' ],
				[
					'key'           => 'field_xf_webhook',
					'label'         => 'Skicka inskick till en webhook',
					'name'          => 'xf_webhook',
					'type'          => 'true_false',
					'ui'            => 1,
					'default_value' => 0,
					'instructions'  => 'Varje inskick skickas som JSON till adressen nedan, t.ex. en Zapier-zap, efter att det sparats och mailats. Mailet går alltid ändå. Slås alltid av vid import av formuläret.',
				],
				[
					'key'               => 'field_xf_webhook_url',
					'label'             => 'Adress',
					'name'              => 'xf_webhook_url',
					'type'              => 'url',
					'placeholder'       => 'https://hooks.zapier.com/hooks/catch/…',
					'instructions'      => 'Bara https.',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_webhook', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_webhook_header_name',
					'label'             => 'Eget huvud: namn',
					'name'              => 'xf_webhook_header_name',
					'type'              => 'text',
					'placeholder'       => 'X-Webhook-Secret',
					'instructions'      => 'Valfritt. För en delad hemlighet som mottagaren kontrollerar.',
					'wrapper'           => [ 'width' => '50' ],
					'conditional_logic' => [ [ [ 'field' => 'field_xf_webhook', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_webhook_header_value',
					'label'             => 'Eget huvud: värde',
					'name'              => 'xf_webhook_header_value',
					'type'              => 'password',
					'instructions'      => 'Följer aldrig med i formulärexporten.',
					'wrapper'           => [ 'width' => '50' ],
					'conditional_logic' => [ [ [ 'field' => 'field_xf_webhook', 'operator' => '==', 'value' => '1' ] ] ],
				],
				[
					'key'               => 'field_xf_webhook_test',
					'label'             => 'Testinskick',
					'name'              => '',
					'type'              => 'message',
					'message'           => '',
					'esc_html'          => 0,
					'new_lines'         => '',
					'conditional_logic' => [ [ [ 'field' => 'field_xf_webhook', 'operator' => '==', 'value' => '1' ] ] ],
				],
			],
		] );
	}

	/**
	 * Autogenererar och låser fältnycklar. Nyckeln sätts en gång och ändras
	 * aldrig – det är den som binder ihop inskick, mail och villkor.
	 */
	public function lock_field_keys( $post_id ): void {
		if ( ! is_numeric( $post_id ) || get_post_type( $post_id ) !== self::CPT_FORM ) {
			return;
		}

		$rows = $_POST['acf']['field_xf_fields'] ?? null;
		if ( ! is_array( $rows ) ) {
			return;
		}

		$used = [];
		foreach ( $rows as $i => $row ) {
			$key = sanitize_key( $row['field_xf_f_key'] ?? '' );

			if ( '' === $key ) {
				$base = sanitize_key( $this->slugify( $row['field_xf_f_label'] ?? '' ) );
				$base = '' !== $base ? $base : 'falt';
				$key  = $base;
				$n    = 2;
				while ( in_array( $key, $used, true ) ) {
					$key = $base . '_' . $n++;
				}
			}

			$used[] = $key;
			$_POST['acf']['field_xf_fields'][ $i ]['field_xf_f_key'] = $key;
		}
	}

	/** Fyller villkors- och regelväljarna med formulärets egna fält. */
	public function populate_field_choices( $field ) {
		$post_id = $this->current_admin_post_id();
		if ( ! $post_id ) {
			return $field;
		}

		$choices = [];
		foreach ( $this->get_fields( $post_id ) as $f ) {
			// En bekräftelse är samma svar en gång till – inget att styra av.
			if ( in_array( $f['type'], self::STATIC_TYPES, true ) || 'confirm' === $f['type'] || '' === $f['key'] ) {
				continue;
			}
			$choices[ $f['key'] ] = sprintf( '%s (%s)', $f['label'], $f['key'] );
		}

		$field['choices'] = $choices;
		return $field;
	}

	/** Fyller bekräftelsefältets väljare med de fält som går att upprepa. */
	public function populate_confirm_choices( $field ) {
		$post_id = $this->current_admin_post_id();
		if ( ! $post_id ) {
			return $field;
		}

		$types   = self::field_type_labels();
		$choices = [];
		foreach ( $this->get_fields( $post_id ) as $f ) {
			if ( '' !== $f['key'] && in_array( $f['type'], self::CONFIRM_TARGETS, true ) ) {
				$choices[ $f['key'] ] = sprintf( '%s (%s, %s)', $f['label'], $types[ $f['type'] ] ?? $f['type'], $f['key'] );
			}
		}

		$field['choices'] = $choices;
		return $field;
	}

	/**
	 * Validerar mottagar- och avsändaradresser i wp-admin. Tillåter flera
	 * adresser separerade med komma.
	 *
	 * @param bool|string $valid
	 * @param mixed       $value
	 * @return bool|string true, eller ett felmeddelande som ACF visar.
	 */
	public function validate_recipients( $valid, $value ) {
		if ( true !== $valid ) {
			return $valid; // Någon annan regel har redan sagt ifrån.
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return $valid;
		}

		$bad = [];
		foreach ( array_map( 'trim', explode( ',', $value ) ) as $address ) {
			if ( '' !== $address && ! $this->valid_email( $address ) ) {
				$bad[] = $address;
			}
		}

		if ( ! $bad ) {
			return true;
		}

		return sprintf(
			1 === count( $bad ) ? 'Ogiltig e-postadress: %s' : 'Ogiltiga e-postadresser: %s',
			implode( ', ', $bad )
		);
	}

	private function current_admin_post_id(): int {
		$id = (int) ( $_GET['post'] ?? $_POST['post_ID'] ?? 0 );
		return $id > 0 && get_post_type( $id ) === self::CPT_FORM ? $id : 0;
	}

	/* ---------------------------------------------------------------------
	 * Läsning av formulärdefinitionen
	 * ------------------------------------------------------------------ */

	/**
	 * Tömmer definitionscachen. Behövs när en definition ändras under samma
	 * körning – i praktiken av testerna, som annars mäter cachen i stället
	 * för koden.
	 */
	public static function flush_fields_cache(): void {
		self::$fields_cache = [];
	}

	/** @return array<int,array<string,mixed>> */
	public function get_fields( int $form_id ): array {
		$cache = &self::$fields_cache;
		if ( isset( $cache[ $form_id ] ) ) {
			return $cache[ $form_id ];
		}

		$rows   = function_exists( 'get_field' ) ? get_field( 'xf_fields', $form_id ) : null;
		$fields = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$type = (string) ( $row['type'] ?? 'text' );
			$key  = sanitize_key( (string) ( $row['key'] ?? '' ) );
			if ( '' === $key && ! in_array( $type, self::STATIC_TYPES, true ) ) {
				continue;
			}

			$fields[] = [
				'type'        => $type,
				'key'         => $key,
				'label'       => (string) ( $row['label'] ?? '' ),
				// Saknas nyckeln helt (formulär sparat före 1.3.0) ska etiketten
				// visas precis som innan – bara en uttrycklig false stänger av den.
				'show_label'  => ! isset( $row['show_label'] ) || ! empty( $row['show_label'] ),
				'placeholder' => (string) ( $row['placeholder'] ?? '' ),
				'help'        => (string) ( $row['help'] ?? '' ),
				'choices'     => $this->parse_choices( (string) ( $row['choices'] ?? '' ) ),
				'default'     => (string) ( $row['default'] ?? '' ),
				'required'    => ! empty( $row['required'] ),
				'width'       => in_array( $row['width'] ?? 'full', [ 'half', 'third' ], true ) ? $row['width'] : 'full',
				'cond_field'  => sanitize_key( (string) ( $row['cond_field'] ?? '' ) ),
				'cond_value'  => (string) ( $row['cond_value'] ?? '' ),
				'stats'       => ! empty( $row['stats'] ) && in_array( $type, self::STATS_TYPES, true ),
				// '' = automatiskt, 'off' = inget, annars en token ur AUTOCOMPLETE.
				'autocomplete' => self::clean_autocomplete( $row['autocomplete'] ?? '' ),
				// Landsväljare (1.12.0). Bara telefonfält kan ha en; '' i förvalet = sajtens standard.
				'phone_country' => ! empty( $row['phone_country'] ) && 'tel' === $type,
				'phone_default' => self::clean_country( $row['phone_default'] ?? '' ),
				// Bekräftelsefält (1.13.0): nyckeln till fältet som upprepas.
				'confirm'      => 'confirm' === $type ? sanitize_key( (string) ( $row['confirm'] ?? '' ) ) : '',
				'confirm_type' => '',
			];
		}

		return $cache[ $form_id ] = $this->resolve_confirms( $fields );
	}

	/**
	 * Bekräftelsefälten ärver det som gör dem till samma fält en gång till:
	 * typen (confirm_type), om de är obligatoriska, landsväljaren och
	 * autofyllen. Saknar fältet ett villkor ärver det också originalets – en
	 * bekräftelse av ett dolt fält ska inte synas. Pekar fältet inte på
	 * något giltigt (borttaget fält, fel typ, sig självt) blir confirm_type
	 * tom, och då ritas fältet inte ut och kontrolleras inte.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<int,array<string,mixed>>
	 */
	private function resolve_confirms( array $fields ): array {
		$by_key = [];
		foreach ( $fields as $f ) {
			if ( '' !== $f['key'] ) {
				$by_key[ $f['key'] ] = $f;
			}
		}

		foreach ( $fields as $i => $f ) {
			if ( 'confirm' !== $f['type'] ) {
				continue;
			}

			$f['default'] = '';
			$f['stats']   = false;

			$target = $by_key[ $f['confirm'] ] ?? null;
			if ( ! $target || $f['confirm'] === $f['key'] || ! in_array( $target['type'], self::CONFIRM_TARGETS, true ) ) {
				$f['confirm_type'] = '';
				$f['required']     = false;
				$fields[ $i ]      = $f;
				continue;
			}

			$f['confirm_type']  = $target['type'];
			$f['required']      = $target['required'];
			$f['phone_country'] = $target['phone_country'];
			$f['phone_default'] = $target['phone_default'];

			// Samma uppgift om besökaren som originalet: en autofylld adress är
			// ingen felskrivning, och WCAG 1.3.5 gäller båda fälten.
			$token             = $this->autocomplete_for( $target );
			$f['autocomplete'] = '' !== $token ? $token : 'off';

			if ( '' === $f['cond_field'] ) {
				$f['cond_field'] = $target['cond_field'];
				$f['cond_value'] = $target['cond_value'];
			}

			$fields[ $i ] = $f;
		}

		return $fields;
	}

	private static function clean_autocomplete( $value ): string {
		$value = is_string( $value ) ? trim( $value ) : '';
		return 'off' === $value || isset( self::AUTOCOMPLETE[ $value ] ) ? $value : '';
	}

	/* ---------------------------------------------------------------------
	 * Landsväljare för telefonfält (1.12.0)
	 * ------------------------------------------------------------------ */

	/**
	 * Länderna efter filtret relativt_form_phone_countries, rensade så att en
	 * trasig post från en sajt inte kan ge trasig markup.
	 *
	 * @return array<string,array{name:string,dial:string}> ISO-kod => namn och landsnummer
	 */
	public static function phone_countries(): array {
		$list = [];
		foreach ( self::PHONE_COUNTRIES as $iso => [ $name, $dial ] ) {
			$list[ $iso ] = [ 'name' => $name, 'dial' => $dial ];
		}

		$filtered = apply_filters( 'relativt_form_phone_countries', $list );
		$out      = [];
		foreach ( is_array( $filtered ) ? $filtered : [] as $iso => $country ) {
			$iso  = strtoupper( (string) $iso );
			$name = is_array( $country ) ? trim( (string) ( $country['name'] ?? '' ) ) : '';
			$dial = is_array( $country ) ? preg_replace( '/\D+/', '', (string) ( $country['dial'] ?? '' ) ) : '';
			if ( preg_match( '/^[A-Z]{2}$/', $iso ) && '' !== $name && '' !== $dial && '0' !== $dial[0] ) {
				$out[ $iso ] = [ 'name' => $name, 'dial' => $dial ];
			}
		}

		return $out;
	}

	/** Valen i byggarens "Förvalt land": ISO-kod => "Sverige (+46)". */
	public static function phone_country_choices(): array {
		$choices = [];
		foreach ( self::phone_countries() as $iso => $c ) {
			$choices[ $iso ] = $c['name'] . ' (+' . $c['dial'] . ')';
		}
		return $choices;
	}

	/** En giltig ISO-kod ur listan, annars '' (= sajtens standard). Även importens enda väg in. */
	public static function clean_country( $value ): string {
		$value = is_string( $value ) ? strtoupper( trim( $value ) ) : '';
		return isset( self::phone_countries()[ $value ] ) ? $value : '';
	}

	/**
	 * Flaggan som emoji, räknad ur landskoden (två regionala indikatorer).
	 * Windows ritar dem som två bokstäver i stället för en flagga – det läses
	 * fortfarande som landskoden, så väljaren går att använda.
	 */
	private static function flag_emoji( string $iso ): string {
		$iso = strtoupper( $iso );
		if ( ! preg_match( '/^[A-Z]{2}$/', $iso ) || ! function_exists( 'mb_chr' ) ) {
			return '';
		}
		return mb_chr( 0x1F1E6 + ord( $iso[0] ) - 65, 'UTF-8' ) . mb_chr( 0x1F1E6 + ord( $iso[1] ) - 65, 'UTF-8' );
	}

	/**
	 * Landet ett inskrivet nummer i internationell form hör till (+47 … eller
	 * 0047 …), eller '' om numret inte börjar med ett känt landsnummer. Längsta
	 * landsnumret vinner; vid lika vinner det som står först i listan, så +1
	 * blir USA. Speglas av matchDial() i relativt-formular.js.
	 */
	private static function phone_country_of( string $value, array $countries ): string {
		$value  = trim( $value );
		$digits = preg_replace( '/\D+/', '', $value ) ?? '';
		if ( str_starts_with( $value, '00' ) ) {
			$digits = substr( $digits, 2 );
		} elseif ( ! str_starts_with( $value, '+' ) ) {
			return '';
		}

		$best = '';
		$len  = 0;
		foreach ( $countries as $iso => $c ) {
			if ( strlen( $c['dial'] ) > $len && str_starts_with( $digits, $c['dial'] ) ) {
				$best = (string) $iso;
				$len  = strlen( $c['dial'] );
			}
		}
		return $best;
	}

	/** Landet fältet börjar med: byggarens val, annars filtret, annars Sverige, annars första landet. */
	private function phone_default_for( array $f, array $countries ): string {
		$iso = (string) ( $f['phone_default'] ?? '' );
		if ( ! isset( $countries[ $iso ] ) ) {
			$iso = strtoupper( (string) apply_filters( 'relativt_form_phone_default_country', 'SE', $f ) );
		}
		if ( ! isset( $countries[ $iso ] ) ) {
			$iso = (string) array_key_first( $countries );
		}
		return $iso;
	}

	/**
	 * Telefonfältet med landsväljare. Själva numret är ett vanligt tel-fält med
	 * fältets id och namn, förifyllt med landsnumret (+46 ), så allt som läser
	 * fältet – validering, villkor, inskick – ser precis det som förut. Rullistan
	 * är bara ett hjälpmedel: den saknar namn, bär data-xf-aux och skickas aldrig
	 * med. Den syns som flagga + pil; själva <select>:en ligger osynlig ovanpå, så
	 * tangentbord, skärmläsare och mobilens egen väljare fungerar som vanligt.
	 */
	private function render_phone_country( array $f, string $id, string $name, string $value, string $ph, string $hints, string $required ): void {
		$countries = self::phone_countries();
		if ( ! $countries ) {
			return;
		}

		$selected = '' !== trim( $value ) ? self::phone_country_of( $value, $countries ) : '';
		if ( '' === $selected ) {
			$selected = $this->phone_default_for( $f, $countries );
		}
		if ( '' === trim( $value ) ) {
			$value = '+' . $countries[ $selected ]['dial'] . ' ';
		}

		$msg = $this->messages();

		echo '<div class="xf-phone"><span class="xf-phone-cc">'; // phpcs:ignore
		echo '<span class="xf-phone-flag" aria-hidden="true">' . esc_html( self::flag_emoji( $selected ) ) . '</span>';
		echo '<span class="xf-phone-arrow" aria-hidden="true"></span>';
		echo '<select class="xf-phone-select" id="' . esc_attr( $id . '-cc' ) . '" aria-label="' . esc_attr( $msg['phone_country'] ?? 'Land och landsnummer' ) . '" data-xf-aux>'; // phpcs:ignore
		foreach ( $countries as $iso => $c ) {
			$flag = self::flag_emoji( (string) $iso );
			printf(
				'<option value="%s" data-dial="%s" data-flag="%s"%s>%s</option>',
				esc_attr( (string) $iso ), esc_attr( $c['dial'] ), esc_attr( $flag ),
				selected( (string) $iso, $selected, false ), // phpcs:ignore
				// Inget flaggtecken först i texten: webbläsarens skriv-för-att-välja matchar
				// början av texten, så "Dan" skulle annars aldrig hitta Danmark.
				esc_html( $c['name'] . ' (+' . $c['dial'] . ')' )
			);
		}
		echo '</select></span>';
		printf(
			'<input class="xf-input xf-phone-input" type="tel" id="%s" name="%s" value="%s"%s%s%s>',
			esc_attr( $id ), esc_attr( $name ), esc_attr( $value ), $ph, $hints, $required // phpcs:ignore
		);
		echo '</div>';
	}

	/**
	 * Autocomplete-värdet ett fält renderas med, eller '' för inget attribut.
	 *
	 * Automatiskt: e-post, telefon och URL efter typen; textfält efter
	 * nyckeln (AUTOCOMPLETE_GUESS), så att befintliga formulär med fält som
	 * Namn och Företag klarar WCAG 1.3.5 utan att någon behöver öppna dem.
	 */
	public function autocomplete_for( array $f ): string {
		$type   = (string) ( $f['type'] ?? '' );
		if ( 'confirm' === $type ) {
			$type = (string) ( $f['confirm_type'] ?? '' );
		}
		$choice = self::clean_autocomplete( $f['autocomplete'] ?? '' );

		if ( ! in_array( $type, [ 'text', 'email', 'tel', 'url' ], true ) || 'off' === $choice ) {
			return '';
		}
		if ( '' !== $choice ) {
			return $choice;
		}
		if ( 'text' !== $type ) {
			return $type; // email, tel och url är både typ och token.
		}

		$key = preg_replace( '/[^a-z0-9]/', '', strtolower( (string) ( $f['key'] ?? '' ) ) );
		foreach ( self::AUTOCOMPLETE_GUESS as $token => $keys ) {
			if ( in_array( $key, $keys, true ) ) {
				return $token;
			}
		}
		return '';
	}

	/**
	 * "varde : Etikett" eller bara "Etikett" per rad.
	 *
	 * @return array<string,string> värde => etikett
	 */
	private function parse_choices( string $raw ): array {
		$out = [];
		foreach ( preg_split( '/\R/', $raw ) ?: [] as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( str_contains( $line, ':' ) ) {
				[ $value, $label ] = array_map( 'trim', explode( ':', $line, 2 ) );
			} else {
				$value = $label = $line;
			}
			if ( '' !== $value ) {
				$out[ $value ] = $label;
			}
		}
		return $out;
	}

	/**
	 * Hämtar en inställning för ett formulär.
	 *
	 * Kedjan är formulärets eget värde → sajtens standardvärde → koden's
	 * fallback. Standardvärdena gör att ett nytt formulär inte börjar tomt
	 * på varje ny sajt: avsändarnamn, tackrutans texter och samtyckestexten
	 * sätts en gång under Formulär → Standardvärden och ärvs sedan.
	 */
	private function setting( int $form_id, string $name, $fallback = '' ) {
		$value = function_exists( 'get_field' ) ? get_field( $name, $form_id ) : null;

		if ( null !== $value && '' !== $value ) {
			return $value;
		}

		if ( class_exists( 'Relativt_Form_Settings', false ) ) {
			$default = Relativt_Form_Settings::get( $name );
			if ( '' !== $default ) {
				// 1.15.0: sajtens standardtexter kan översättas. Formulärets eget värde ovan rörs aldrig.
				return Relativt_Form_I18n::setting( $name, $default );
			}
		}

		return $fallback;
	}

	/** Sparar formuläret inskick i WordPress? Statistiksidan räknar bara sparade inskick. */
	public function stores_entries( int $form_id ): bool {
		return (bool) $this->setting( $form_id, 'xf_store', true );
	}

	/* ---------------------------------------------------------------------
	 * Sidkontext och alternativ (1.16.0)
	 * ------------------------------------------------------------------ */

	/**
	 * Är "Koppla inskicket till sidan" på? Av som standard. Med inställningen
	 * av är post-ID:t 0 överallt, och formuläret beter sig exakt som i 1.15.0.
	 */
	public function post_context_enabled( int $form_id ): bool {
		return (bool) $this->setting( $form_id, 'xf_post_context', false );
	}

	/**
	 * Posten formuläret ritas ut på, eller 0. Bara en enskild post räknas –
	 * på ett arkiv svarar get_queried_object_id() med termens id – och bara
	 * en post som vem som helst kan se, samma krav som vid inskicket.
	 */
	private function current_post_id(): int {
		if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
			return 0;
		}
		$post_id = (int) get_queried_object_id();
		return $this->usable_post( $post_id ) ? $post_id : 0;
	}

	/** Finns posten och är den publik? Utkast, privata och borttagna poster ger 0. */
	private function usable_post( int $post_id ): bool {
		return $post_id > 0 && function_exists( 'is_post_publicly_viewable' ) && is_post_publicly_viewable( $post_id );
	}

	/**
	 * Värdet i det dolda kontextfältet: post-ID och en signatur över
	 * formulär-ID och post-ID. Signaturen är densamma för alla besökare på
	 * sidan och tål därför sidcache. Den visar att formuläret har ritats ut
	 * på just den posten – vem som helst kan läsa den i markupen, men ingen
	 * kan räkna fram den för en annan post.
	 */
	private function post_token( int $form_id, int $post_id ): string {
		return $post_id . ':' . $this->sign( 'post|' . $form_id . '|' . $post_id );
	}

	/**
	 * Post-ID:t ur ett inskick, eller 0. Saknas fältet (markup från före
	 * 1.16.0, eller inställningen var av när sidan cachades), är signaturen
	 * fel eller posten inte längre publik, blir det 0 – aldrig ett fel.
	 */
	private function submitted_post_id( int $form_id, array $body ): int {
		$raw = $body['fields'][ self::POST_FIELD ] ?? '';
		if ( ! is_string( $raw ) || ! preg_match( '/^(\d{1,20}):([a-f0-9]{64})$/', $raw, $m ) ) {
			return 0;
		}
		$post_id = (int) $m[1];
		if ( ! hash_equals( $this->sign( 'post|' . $form_id . '|' . $post_id ), $m[2] ) ) {
			return 0;
		}
		return $this->usable_post( $post_id ) ? $post_id : 0;
	}

	/**
	 * Kör filtret relativt_form_field_choices på formulärets val-fält.
	 *
	 * Samma metod används när formuläret ritas ut, när ett inskick valideras
	 * och när GET /form svarar, så att det som visas och det som godkänns
	 * kommer från en och samma källa. Ändrar filtret ingenting – som när ingen
	 * lyssnar – lämnas fältet orört, utan några nya nycklar.
	 *
	 * Ett fält vars lista filtrerats får nyckeln 'disabled': de tekniska
	 * värdena för de spärrade alternativen. choices behåller formen
	 * värde => etikett, så att villkor, mottagarregler, mailet och
	 * statistiken fungerar som förut.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @param string                         $phase 'render', 'validate' eller 'definition'.
	 * @return array<int,array<string,mixed>>
	 */
	private function filter_choices( int $form_id, array $fields, int $post_id, string $phase ): array {
		foreach ( $fields as $i => $f ) {
			if ( ! in_array( $f['type'], self::CHOICE_TYPES, true ) || '' === $f['key'] ) {
				continue;
			}

			$list = [];
			foreach ( $f['choices'] as $value => $label ) {
				$list[] = [ 'value' => (string) $value, 'label' => (string) $label, 'disabled' => false ];
			}

			/**
			 * Alternativen i ett val-fält (Rullista, Radioknappar, Val-knappar,
			 * Flerval). 1.16.0.
			 *
			 * Körs på samma sätt när formuläret ritas ut och när ett inskick
			 * valideras. Listan får därför inte bero på $context['phase'] – fasen
			 * är bara en upplysning. Använd $context['post_id'], aldrig
			 * get_the_ID(): vid inskicket finns ingen global post.
			 *
			 * @param array<int,array{value:string,label:string,disabled:bool}> $list    Fältets alternativ, i ordning.
			 * @param array                                                    $field   Fältet: key, type, label m.m.
			 * @param int                                                      $form_id Formulärets id.
			 * @param array{post_id:int,phase:string}                          $context post_id är 0 om sidan är okänd
			 *                                                                          eller "Koppla inskicket till sidan" är av.
			 */
			$filtered = apply_filters( 'relativt_form_field_choices', $list, $f, $form_id, [ 'post_id' => $post_id, 'phase' => $phase ] );
			if ( $filtered === $list ) {
				continue;
			}

			[ $choices, $disabled ] = self::normalize_choices( $filtered );

			$fields[ $i ]['choices']  = $choices;
			$fields[ $i ]['disabled'] = $disabled;
		}

		return $fields;
	}

	/**
	 * Gör filtrets svar till choices (värde => etikett) och listan med
	 * spärrade värden. Tål det mesta: en lista med value/label/disabled, eller
	 * värde => etikett. Tomma värden hoppas över; finns ett värde två gånger
	 * gäller det första. Något annat än en lista ger en tom lista.
	 *
	 * @param mixed $list
	 * @return array{0:array<string,string>,1:array<int,string>}
	 */
	private static function normalize_choices( $list ): array {
		$choices  = [];
		$disabled = [];

		foreach ( is_array( $list ) ? $list : [] as $key => $item ) {
			if ( is_array( $item ) ) {
				$value = trim( (string) ( $item['value'] ?? '' ) );
				$label = (string) ( $item['label'] ?? $value );
				$off   = ! empty( $item['disabled'] );
			} elseif ( is_scalar( $item ) && is_string( $key ) ) {
				$value = trim( $key );
				$label = (string) $item;
				$off   = false;
			} else {
				continue;
			}

			if ( '' === $value || array_key_exists( $value, $choices ) ) {
				continue;
			}
			$choices[ $value ] = '' !== trim( $label ) ? $label : $value;
			if ( $off ) {
				$disabled[] = $value;
			}
		}

		return [ $choices, $disabled ];
	}

	/** Är värdet ett av fältets spärrade alternativ? */
	private static function is_disabled_choice( array $f, $value ): bool {
		return ! empty( $f['disabled'] ) && in_array( (string) $value, $f['disabled'], true );
	}

	/**
	 * Ett förval får aldrig välja ett spärrat alternativ – varken
	 * standardvärdet, ett shortcode-attribut eller (i JS) en URL-parameter.
	 * Rör bara fält som har spärrade alternativ.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @param array<string,string>           $presets
	 * @return array{0:array<int,array<string,mixed>>,1:array<string,string>}
	 */
	private static function drop_disabled_presets( array $fields, array $presets ): array {
		foreach ( $fields as $i => $f ) {
			if ( empty( $f['disabled'] ) ) {
				continue;
			}
			$clean = static function ( string $value ) use ( $f ): string {
				if ( 'checkboxes' !== $f['type'] ) {
					return self::is_disabled_choice( $f, trim( $value ) ) ? '' : $value;
				}
				$kept = array_filter( array_map( 'trim', explode( ',', $value ) ), static fn( $v ) => ! self::is_disabled_choice( $f, $v ) );
				return implode( ', ', $kept );
			};
			$fields[ $i ]['default'] = $clean( (string) $f['default'] );
			if ( isset( $presets[ $f['key'] ] ) ) {
				$presets[ $f['key'] ] = $clean( (string) $presets[ $f['key'] ] );
			}
		}
		return [ $fields, $presets ];
	}

	/** Gallringstiden i dagar, 0 = aldrig. Samma tolkning som run_cleanup(). */
	public function retention_days( int $form_id ): int {
		return max( 0, (int) $this->setting( $form_id, 'xf_retention', self::DEFAULT_RETENTION ) );
	}

	/* ---------------------------------------------------------------------
	 * Flerstegsformulär (1.14.0)
	 * ------------------------------------------------------------------ */

	/**
	 * Fältlistan uppdelad i steg vid varje rad av typen "Nytt steg".
	 *
	 * Fälten före första stegraden är steg 1, med rubriken från inställningen
	 * xf_step_first_title. Ett steg utan fält – stegraden står först eller
	 * sist, eller två stegrader i rad – tas bort, så att besökaren aldrig
	 * hamnar i ett tomt steg. Stegraden själv ingår inte i stegets fält.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<int,array{title:string,help:string,cond_field:string,cond_value:string,fields:array}>
	 */
	public function split_steps( int $form_id, array $fields ): array {
		$steps   = [];
		$current = [
			'title'      => trim( (string) $this->setting( $form_id, 'xf_step_first_title', '' ) ),
			'help'       => '',
			'cond_field' => '',
			'cond_value' => '',
			'fields'     => [],
		];

		foreach ( $fields as $f ) {
			if ( 'step' !== $f['type'] ) {
				$current['fields'][] = $f;
				continue;
			}
			if ( $current['fields'] ) {
				$steps[] = $current;
			}
			$current = [
				'title'      => trim( (string) $f['label'] ),
				'help'       => trim( (string) $f['help'] ),
				'cond_field' => (string) $f['cond_field'],
				'cond_value' => (string) $f['cond_value'],
				'fields'     => [],
			];
		}
		if ( $current['fields'] ) {
			$steps[] = $current;
		}

		return $steps;
	}

	/**
	 * Är formuläret ett flerstegsformulär? Kräver BÅDE att reglaget är på
	 * och att fältlistan ger minst två steg. Annars renderas, valideras och
	 * exponeras formuläret precis som före 1.14.0 – med eventuella stegrader
	 * som vanliga rubriker.
	 *
	 * @param array<int,array<string,mixed>>|null $fields Redan hämtade fält, annars hämtas de.
	 */
	public function is_multistep( int $form_id, ?array $fields = null ): bool {
		if ( ! $this->setting( $form_id, 'xf_multistep' ) ) {
			return false;
		}

		$fields ??= $this->get_fields( $form_id );

		return count( $this->split_steps( $form_id, $fields ) ) >= 2;
	}

	/**
	 * Stegraderna som rubriker – för formulär där flerstegsläget inte gäller.
	 * Rubriken är det närmaste en stegrad betyder i ett vanligt formulär, och
	 * den kan inte bli ett fält som kräver svar.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<int,array<string,mixed>>
	 */
	private function steps_as_headings( array $fields ): array {
		foreach ( $fields as $i => $f ) {
			if ( 'step' === $f['type'] ) {
				$fields[ $i ]['type'] = 'heading';
			}
		}
		return $fields;
	}

	/**
	 * Stegvillkoren per fältnyckel: fälten i ett steg med villkor ärver det,
	 * utöver sitt eget. Ett överhoppat steg ska varken kräva svar eller
	 * skicka med något – på servern lika lite som i webbläsaren.
	 * Tom lista när formuläret inte är ett flerstegsformulär.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @return array<string,array{0:string,1:string}> nyckel => [ styrfält, värde ]
	 */
	private function step_gates( int $form_id, array $fields ): array {
		if ( ! $this->is_multistep( $form_id, $fields ) ) {
			return [];
		}

		$gates = [];
		foreach ( $this->split_steps( $form_id, $fields ) as $step ) {
			if ( '' === $step['cond_field'] ) {
				continue;
			}
			foreach ( $step['fields'] as $f ) {
				if ( '' !== $f['key'] ) {
					$gates[ $f['key'] ] = [ $step['cond_field'], $step['cond_value'] ];
				}
			}
		}

		return $gates;
	}

	/** Är fältets steg öppet? Fält utan stegvillkor är alltid det. */
	private function gate_open( array $gates, string $key, array $flat ): bool {
		if ( ! isset( $gates[ $key ] ) ) {
			return true;
		}
		return $this->matches_any( $flat[ $gates[ $key ][0] ] ?? [], $gates[ $key ][1] );
	}

	/**
	 * Nästa- eller Tillbaka-knappen.
	 *
	 * Nästa-knappen ärver skicka-knappens temaklasser som standard (filtren
	 * relativt_form_submit_class m.fl.), så att den ser ut som skicka-knappen
	 * på en sajt som lånar temats knappstil. Tillbaka-knappen gör det inte –
	 * den är en sekundär knapp. Båda kan styras för sig med
	 * relativt_form_step_button_class, _text_class och _icon_class, som får
	 * riktningen ('next' eller 'prev') som tredje argument.
	 *
	 * Ikonen väljs i byggaren och kan bytas ut med relativt_form_step_icon,
	 * på samma sätt som relativt_form_submit_icon.
	 */
	private function render_step_button( int $form_id, string $dir ): string {
		$next     = 'next' === $dir;
		$text     = (string) $this->setting( $form_id, $next ? 'xf_step_next_text' : 'xf_step_prev_text', Relativt_Form_I18n::t( $next ? 'Nästa' : 'Tillbaka' ) );
		$icon_key = Relativt_Form_Icons::normalize(
			$this->setting( $form_id, $next ? 'xf_step_next_icon' : 'xf_step_prev_icon', $next ? Relativt_Form_Icons::STANDARD : Relativt_Form_Icons::STANDARD_LEFT )
		);
		$icon     = (string) apply_filters( 'relativt_form_step_icon', Relativt_Form_Icons::svg( $icon_key ), $form_id, $dir, $icon_key );

		$inherit = static fn( string $filter ): string => $next ? (string) apply_filters( $filter, '', $form_id ) : '';

		$btn_classes  = trim( 'xf-step-btn xf-' . $dir . ' ' . (string) apply_filters( 'relativt_form_step_button_class', $inherit( 'relativt_form_submit_class' ), $form_id, $dir ) );
		$text_classes = trim( 'xf-step-btn-text ' . (string) apply_filters( 'relativt_form_step_button_text_class', $inherit( 'relativt_form_submit_text_class' ), $form_id, $dir ) );
		$icon_classes = trim( 'xf-step-btn-icon ' . (string) apply_filters( 'relativt_form_step_button_icon_class', $inherit( 'relativt_form_submit_icon_class' ), $form_id, $dir ) );

		$icon_html = '' !== $icon
			? '<span class="' . esc_attr( $icon_classes ) . '" aria-hidden="true">' . wp_kses( $icon, self::svg_kses() ) . '</span>'
			: '';
		$text_html = '<span class="' . esc_attr( $text_classes ) . '">' . esc_html( $text ) . '</span>';

		return sprintf(
			'<button type="button" class="%s" data-xf-%s>%s</button>',
			esc_attr( $btn_classes ),
			esc_attr( $dir ),
			$next ? $text_html . $icon_html : $icon_html . $text_html
		);
	}

	/**
	 * Stegindikatorn och stegen. Bara för flerstegsformulär – ett vanligt
	 * formulär renderas av samma rader som före 1.14.0.
	 *
	 * Stegen ritas alla på servern. Det första är aktivt; de övriga döljs med
	 * CSS och visas av JS ett i taget. Villkor på ett steg skrivs som
	 * data-attribut och utvärderas av JS (som hoppar över stegen) och av
	 * servern (som hoppar över fälten i dem, se step_gates()).
	 *
	 * @param array<int,array<string,mixed>> $steps Ur split_steps().
	 */
	private function render_steps( int $form_id, array $steps, string $uid, array $presets, array $resolved ): string {
		$total     = count( $steps );
		$indicator = (string) $this->setting( $form_id, 'xf_step_indicator', 'bar' );
		$indicator = isset( self::STEP_INDICATORS[ $indicator ] ) ? $indicator : 'bar';

		/*
		 * Mallen för "Steg 2 av 4". Ligger i markupen så att JS kan räkna om
		 * den när ett steg hoppas över, utan en egen översättningskanal.
		 */
		$template = $this->step_counter( $form_id );
		$counter  = strtr( $template, [ '{current}' => '1', '{total}' => (string) $total ] );

		$html  = '<div class="xf-progress xf-progress--' . esc_attr( $indicator ) . '" data-xf-progress>';
		$html .= '<p class="xf-progress-text' . ( 'none' === $indicator ? ' xf-sr-only' : '' ) . '" data-xf-progress-text data-xf-template="' . esc_attr( $template ) . '" aria-live="polite">' . esc_html( $counter ) . '</p>';
		if ( 'bar' === $indicator ) {
			$html .= '<div class="xf-progress-bar" aria-hidden="true"><span class="xf-progress-fill" style="width: ' . esc_attr( (string) round( 100 / $total, 3 ) ) . '%"></span></div>';
		}
		$html .= '</div>';

		$html .= '<div class="xf-steps">';
		foreach ( $steps as $i => $step ) {
			$title_id = $uid . '-step-' . $i;
			$attrs    = [
				'class'        => 'xf-step' . ( 0 === $i ? ' is-active' : '' ),
				'data-xf-step' => (string) $i,
				'role'         => 'group',
				// Fokus flyttas hit vid stegbyte, så att skärmläsaren läser upp rubriken.
				'tabindex'     => '-1',
			];
			if ( '' !== $step['title'] ) {
				$attrs['aria-labelledby'] = $title_id;
			} else {
				$attrs['aria-label'] = strtr( $template, [ '{current}' => (string) ( $i + 1 ), '{total}' => (string) $total ] );
			}
			if ( '' !== $step['cond_field'] ) {
				$attrs['data-xf-step-cond-field'] = $step['cond_field'];
				$attrs['data-xf-step-cond-value'] = $step['cond_value'];
			}

			$html .= '<div';
			foreach ( $attrs as $k => $v ) {
				$html .= ' ' . $k . '="' . esc_attr( $v ) . '"';
			}
			$html .= '>';

			if ( '' !== $step['title'] ) {
				$html .= '<p class="xf-step-title" id="' . esc_attr( $title_id ) . '">' . esc_html( $step['title'] ) . '</p>';
			}
			if ( '' !== $step['help'] ) {
				$html .= '<p class="xf-step-help">' . esc_html( $step['help'] ) . '</p>';
			}

			$html .= '<div class="xf-grid">';
			foreach ( $step['fields'] as $field ) {
				$html .= $this->render_field( $field, $uid, $presets, $resolved );
			}
			$html .= '</div></div>';
		}
		$html .= '</div>';

		return $html;
	}

	/* ---------------------------------------------------------------------
	 * Shortcode och rendering
	 * ------------------------------------------------------------------ */

	public function register_shortcode(): void {
		add_shortcode( 'relativt_formular', [ $this, 'render_shortcode' ] );
	}

	public function render_shortcode( $atts ): string {
		$atts    = is_array( $atts ) ? $atts : [];
		$form_id = (int) ( $atts['id'] ?? 0 );

		if ( ! $form_id || get_post_type( $form_id ) !== self::CPT_FORM ) {
			return current_user_can( 'edit_posts' )
				? '<p class="relativt-form-notice">Formuläret hittades inte. Kontrollera id i shortcoden.</p>'
				: '';
		}

		/*
		 * 1.12.1: REST-rutterna tar bara emot inskick till publicerade
		 * formulär. Ett utkast som ändå ritades ut skulle se ut att fungera
		 * och sedan svara "Okänt formulär" när besökaren tryckt på Skicka.
		 * Redaktörer får veta varför; besökare ser ingenting.
		 */
		if ( ! $this->is_published_form( $form_id ) ) {
			return current_user_can( 'edit_posts' )
				? '<p class="relativt-form-notice">Formuläret är inte publicerat och tar inte emot inskick. Publicera det för att visa det för besökare.</p>'
				: '';
		}

		$fields = $this->get_fields( $form_id );
		if ( ! $fields ) {
			return current_user_can( 'edit_posts' )
				? '<p class="relativt-form-notice">Formuläret saknar fält.</p>'
				: '';
		}

		// Idempotent: har relativt_form_always_enqueue stängts av laddas
		// filerna först här, när vi vet att ett formulär faktiskt renderas.
		if ( function_exists( 'wp_enqueue_style' ) ) {
			$this->enqueue_assets();
		}

		// Alla shortcode-attribut som matchar en fältnyckel blir förvalt värde.
		$presets = [];
		foreach ( $fields as $f ) {
			if ( '' !== $f['key'] && isset( $atts[ $f['key'] ] ) ) {
				$presets[ $f['key'] ] = (string) $atts[ $f['key'] ];
			}
		}

		return $this->render_form( $form_id, $presets, (string) ( $atts['class'] ?? '' ) );
	}

	private function render_form( int $form_id, array $presets, string $extra_class = '' ): string {
		$fields = $this->get_fields( $form_id );
		$uid    = 'xf-' . $form_id . '-' . wp_rand( 1000, 9999 );

		/*
		 * Sidkontext och alternativ (1.16.0). Med "Koppla inskicket till sidan"
		 * av är post-ID:t 0, och utan lyssnare på relativt_form_field_choices
		 * är fälten orörda – formuläret ritas då byte för byte som i 1.15.0.
		 */
		$post_id              = $this->post_context_enabled( $form_id ) ? $this->current_post_id() : 0;
		$fields               = $this->filter_choices( $form_id, $fields, $post_id, 'render' );
		[ $fields, $presets ] = self::drop_disabled_presets( $fields, $presets );

		/*
		 * Flerstegsformulär (1.14.0). Allt nedan som rör steg sker BARA när
		 * $multistep är sant. Ett formulär utan steg renderas av exakt samma
		 * rader som före 1.14.0 – tests/fixtures/render-1.13.0.json bevakar
		 * det byte för byte. Därför står PHP-taggarna för stegen i vänsterkanten
		 * längre ned: en indragen tagg hade lagt till blanktecken i markupen.
		 */
		$multistep = $this->is_multistep( $form_id, $fields );
		$steps     = $multistep ? $this->split_steps( $form_id, $fields ) : [];
		if ( ! $multistep ) {
			$fields = $this->steps_as_headings( $fields );
		}

		/*
		 * id och name på <form> läses av GA4:s förbättrade mätning som
		 * form_id och form_name. id:t bygger på post-ID (stabilt när titeln
		 * ändras); förekommer samma formulär igen på sidan (t.ex. i en modal)
		 * får det en löpnummer-ändelse så att id:t förblir unikt.
		 */
		self::$render_count[ $form_id ] = ( self::$render_count[ $form_id ] ?? 0 ) + 1;
		$dom_id    = 'relativt-formular-' . $form_id . ( self::$render_count[ $form_id ] > 1 ? '-' . self::$render_count[ $form_id ] : '' );
		$dom_name  = html_entity_decode( wp_strip_all_tags( (string) get_the_title( $form_id ) ), ENT_QUOTES, 'UTF-8' );

		/*
		 * Villkoren utvärderas redan här på servern, utifrån förval och
		 * standardvärden. Rätt fält är alltså synligt direkt vid första
		 * målningen – ingen blink, och formuläret fungerar även om JS inte
		 * hinner eller lyckas laddas. JS tar sedan över vid varje ändring.
		 */
		$resolved = [];
		foreach ( $fields as $f ) {
			if ( '' === $f['key'] ) {
				continue;
			}
			$value                 = $presets[ $f['key'] ] ?? $f['default'];
			$resolved[ $f['key'] ] = [ $value, $f['choices'][ $value ] ?? $value ];
		}

		$classes = [ 'relativt-form' ];
		foreach ( preg_split( '/\s+/', trim( $extra_class ) ) ?: [] as $c ) {
			if ( '' !== $c ) {
				$classes[] = sanitize_html_class( $c );
			}
		}

		$step_attrs = '';
		if ( $multistep ) {
			$animation = (string) $this->setting( $form_id, 'xf_step_animation', 'slide' );
			$animation = isset( self::STEP_ANIMATIONS[ $animation ] ) ? $animation : 'slide';
			// is-first-step sätts redan här, så att knapparna står rätt innan JS hunnit starta.
			array_push( $classes, 'xf-multistep', 'xf-anim-' . $animation, 'is-first-step' );
			$step_attrs = ' data-xf-steps="' . esc_attr( (string) count( $steps ) ) . '"';
		}

		ob_start();
		?>
		<div class="<?php echo esc_attr( implode( ' ', $classes ) ); ?>"
			data-xf-form="<?php echo esc_attr( (string) $form_id ); ?>"
			data-xf-rest="<?php echo esc_url( rest_url( self::REST_NS . '/' ) ); ?>"<?php echo $step_attrs; // phpcs:ignore WordPress.Security.EscapeOutput -- escapad ovan. ?>>

			<form class="xf-form" id="<?php echo esc_attr( $dom_id ); ?>" name="<?php echo esc_attr( $dom_name ); ?>" novalidate autocomplete="on">
<?php if ( $multistep ) : ?>
				<?php echo $this->render_steps( $form_id, $steps, $uid, $presets, $resolved ); // phpcs:ignore WordPress.Security.EscapeOutput -- byggs av escapade delar. ?>

<?php else : ?>
				<div class="xf-grid">
					<?php foreach ( $fields as $field ) : ?>
						<?php echo $this->render_field( $field, $uid, $presets, $resolved ); // phpcs:ignore ?>
					<?php endforeach; ?>
				</div>
<?php endif; echo $this->render_post_context( $form_id, $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapad i metoden. Tom sträng utan sidkontext, så markupen är oförändrad. ?>

				<?php if ( $this->setting( $form_id, 'xf_consent_box' ) ) : ?>
					<div class="xf-field xf-field--full xf-type-consent">
						<label class="xf-check">
							<input type="checkbox" name="xf_consent" value="1" class="xf-check-input" required>
							<span class="xf-check-box" aria-hidden="true"></span>
							<span class="xf-check-text"><?php echo wp_kses_post( $this->setting( $form_id, 'xf_consent', '' ) ); ?></span>
						</label>
						<p class="xf-error" data-xf-error="xf_consent" role="alert"></p>
					</div>
				<?php endif; ?>

				<?php
				/*
				 * Turnstile bara när formuläret kräver det OCH båda nycklarna
				 * finns. Utan secret kan servern inte verifiera något, och en
				 * widget som ändå kräver en token vore bara friktion.
				 * Skriptet köas härifrån, oberoende av always_enqueue: det är
				 * ett tredjepartsanrop som inte ska ske på sidor utan formulär.
				 *
				 * Flerstegsformulär (1.14.0): widgeten ligger i sista steget, dold
				 * tills besökaren kommer dit. Utan klassen cf-turnstile hoppar
				 * Cloudflares implicita rendering över den, och JS renderar den
				 * när sista steget visas – inte i en dold behållare.
				 */
				$turnstile = $this->turnstile_state( $form_id );
				if ( 'active' === $turnstile['state'] ) :
					if ( function_exists( 'wp_enqueue_script' ) ) {
						wp_enqueue_script( 'relativt-formular-turnstile', 'https://challenges.cloudflare.com/turnstile/v0/api.js', [], null, true );
					}
					?>
					<div class="xf-field xf-field--full xf-type-turnstile">
						<div class="xf-turnstile<?php echo $multistep ? '' : ' cf-turnstile'; ?>" data-sitekey="<?php echo esc_attr( $turnstile['site_key'] ); ?>" data-xf-turnstile<?php echo $multistep ? ' data-xf-turnstile-defer' : ''; ?>></div>
						<p class="xf-error" data-xf-error="turnstile" role="alert"></p>
					</div>
				<?php endif; ?>

				<div class="xf-actions">
					<?php
					/*
					 * Knappen bär inga temaklasser som standard – motorn ska
					 * fungera lika bra på en sajt utan sidbyggare. Sajter som
					 * vill ärva sitt eget knapputseende filtrerar in sina
					 * klasser i stället; på en Oxygen-sajt är det typiskt
					 * 'btn' på knappen, 'ct-text-block' på texten och
					 * 'ct-fancy-icon' på ikonen, eftersom temats
					 * knappanimation letar efter just dem.
					 *
					 * Ikonen väljs per formulär i byggaren (xf_submit_icon) ur
					 * Relativt_Form_Icons. Förvalet är pilen knappen alltid haft
					 * (icon-right ur Material Symbols), så formulär som aldrig
					 * valt något ser likadana ut. Alla ikoner använder
					 * currentColor så de ärver knappens textfärg – med en
					 * hårdkodad färg blir de fel så fort knappen byter kulör.
					 * Storleken styrs av --xf-icon-size i CSS:en.
					 *
					 * Filtret får det valda SVG:t som utgångsvärde och nyckeln
					 * som tredje argument, så en sajt kan fortfarande byta ut
					 * eller ta bort ikonen i kod.
					 */
					$submit_classes = trim( 'xf-submit ' . (string) apply_filters( 'relativt_form_submit_class', '', $form_id ) );
					$text_classes   = trim( 'xf-submit-text ' . (string) apply_filters( 'relativt_form_submit_text_class', '', $form_id ) );
					$icon_classes   = trim( 'xf-submit-icon ' . (string) apply_filters( 'relativt_form_submit_icon_class', '', $form_id ) );
					$icon_key       = Relativt_Form_Icons::normalize( $this->setting( $form_id, 'xf_submit_icon', Relativt_Form_Icons::STANDARD ) );
					$icon           = (string) apply_filters(
						'relativt_form_submit_icon',
						Relativt_Form_Icons::svg( $icon_key ),
						$form_id,
						$icon_key
					);

					/*
					 * Flerstegsformulär (1.14.0): Tillbaka och Nästa står före
					 * skicka-knappen. CSS visar Nästa i alla steg utom det sista
					 * och skicka-knappen bara i det sista.
					 */
					if ( $multistep ) {
						echo $this->render_step_button( $form_id, 'prev' ) . $this->render_step_button( $form_id, 'next' ); // phpcs:ignore WordPress.Security.EscapeOutput -- byggs av escapade delar.
					}
					?>
					<button type="submit" class="<?php echo esc_attr( $submit_classes ); ?>"
						data-xf-label="<?php echo esc_attr( $this->setting( $form_id, 'xf_submit_text', Relativt_Form_I18n::t( 'Skicka' ) ) ); ?>"
						data-xf-sending="<?php echo esc_attr( $this->setting( $form_id, 'xf_sending_text', Relativt_Form_I18n::t( 'Skickar…' ) ) ); ?>">
						<span class="<?php echo esc_attr( $text_classes ); ?>"><?php echo esc_html( $this->setting( $form_id, 'xf_submit_text', Relativt_Form_I18n::t( 'Skicka' ) ) ); ?></span>
						<?php if ( '' !== $icon ) : ?>
							<span class="<?php echo esc_attr( $icon_classes ); ?>" aria-hidden="true"><?php echo wp_kses( $icon, self::svg_kses() ); ?></span>
						<?php endif; ?>
					</button>
				</div>

				<?php if ( ! $this->setting( $form_id, 'xf_consent_box' ) && $this->setting( $form_id, 'xf_consent', '' ) ) : ?>
					<div class="xf-consent"><?php echo wp_kses_post( $this->setting( $form_id, 'xf_consent', '' ) ); ?></div>
				<?php endif; ?>

				<p class="xf-form-error" role="alert" aria-live="polite"></p>

				<?php // Honungsfälla. Osynlig för människor, ifylld av bottar. ?>
				<div class="xf-hp" aria-hidden="true">
					<label>Lämna detta fält tomt
						<input type="text" name="xf_website" tabindex="-1" autocomplete="off">
					</label>
				</div>
			</form>

			<?php // tabindex="-1" så att JS kan flytta fokus hit vid tack-läget – utan det är focus() en tyst no-op på en div. ?>
			<div class="xf-thanks" role="status" aria-live="polite" tabindex="-1" hidden>
				<p class="xf-thanks-title"><?php echo esc_html( $this->setting( $form_id, 'xf_thanks_title', Relativt_Form_I18n::t( 'Tack!' ) ) ); ?></p>
				<p class="xf-thanks-text"><?php echo esc_html( $this->setting( $form_id, 'xf_thanks_text', '' ) ); ?></p>
			</div>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Det dolda kontextfältet (1.16.0): post-ID och signatur, se post_token().
	 * Ritas bara när "Koppla inskicket till sidan" är på och formuläret står
	 * på en publik enskild post. Ligger utanför stegen, så att det alltid
	 * följer med inskicket, och bär klassen xf-type-hidden, så att JS
	 * hoppar över det i valideringen.
	 */
	private function render_post_context( int $form_id, int $post_id ): string {
		if ( $post_id <= 0 ) {
			return '';
		}
		return sprintf(
			"\t\t\t\t" . '<div class="xf-field xf-field--full xf-type-hidden xf-post-context" data-xf-key="%1$s" hidden><input type="hidden" name="fields[%1$s]" value="%2$s"></div>' . "\n",
			esc_attr( self::POST_FIELD ),
			esc_attr( $this->post_token( $form_id, $post_id ) )
		);
	}

	private function render_field( array $f, string $uid, array $presets, array $resolved = [] ): string {
		$type  = $f['type'];
		$key   = $f['key'];
		$id    = $uid . '-' . ( '' !== $key ? $key : 'x' );
		$name  = 'fields[' . $key . ']';
		$value = $presets[ $key ] ?? $f['default'];

		/*
		 * Bekräftelsefält (1.13.0) ritas som fältet de upprepar ($as). Utan
		 * giltigt original finns inget att bekräfta – då ritas ingenting,
		 * hellre än ett fält som aldrig kan bli fel. Förval ignoreras.
		 */
		$as = $type;
		if ( 'confirm' === $type ) {
			if ( '' === ( $f['confirm_type'] ?? '' ) ) {
				return '';
			}
			$as    = $f['confirm_type'];
			$value = '';
		}

		$wrap_classes = [ 'xf-field', 'xf-field--' . $f['width'], 'xf-type-' . sanitize_html_class( $type ) ];

		$attrs = [
			'class'      => implode( ' ', $wrap_classes ),
			'data-xf-key'=> $key,
		];
		/*
		 * JS läser flaggan för klientvalideringen. required-ATTRIBUTET räcker
		 * inte: en flervalsgrupp kan inte bära det (då kräver webbläsaren ALLA
		 * rutor), så utan flaggan validerades obligatoriska flerval bara på
		 * servern – en extra rundresa för besökaren.
		 */
		if ( $f['required'] && ! in_array( $type, self::STATIC_TYPES, true ) ) {
			$attrs['data-xf-required'] = '1';
		}
		if ( '' !== $f['cond_field'] ) {
			$attrs['data-xf-cond-field'] = $f['cond_field'];
			$attrs['data-xf-cond-value'] = $f['cond_value'];

			// Dölj bara om villkoret INTE är uppfyllt redan vid renderingen.
			if ( ! $this->matches_any( $resolved[ $f['cond_field'] ] ?? [], $f['cond_value'] ) ) {
				$attrs['hidden'] = 'hidden';
			}
		}
		if ( 'hidden' === $type ) {
			$attrs['hidden'] = 'hidden';
		}
		if ( 'confirm' === $type ) {
			$attrs['data-xf-confirm']      = $f['confirm'];
			$attrs['data-xf-confirm-type'] = $as;
		}

		$attr_str = '';
		foreach ( $attrs as $k => $v ) {
			$attr_str .= ' ' . $k . '="' . esc_attr( (string) $v ) . '"';
		}

		ob_start();

		if ( 'heading' === $type ) {
			echo '<div' . $attr_str . '>'; // phpcs:ignore
			if ( '' !== $f['label'] ) {
				echo '<p class="xf-heading">' . esc_html( $f['label'] ) . '</p>';
			}
			if ( '' !== $f['help'] ) {
				echo '<p class="xf-help">' . esc_html( $f['help'] ) . '</p>';
			}
			echo '</div>';
			return (string) ob_get_clean();
		}

		if ( 'hidden' === $type ) {
			echo '<div' . $attr_str . '><input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '"></div>'; // phpcs:ignore
			return (string) ob_get_clean();
		}

		$required = $f['required'] ? ' required' : '';
		$ph       = '' !== $f['placeholder'] ? ' placeholder="' . esc_attr( $f['placeholder'] ) . '"' : '';

		echo '<div' . $attr_str . '>'; // phpcs:ignore

		/*
		 * Gruppfälten (val-knappar, radio, flerval) kan inte använda <label for>
		 * för själva gruppen. Etiketten får därför ett id, och gruppens wrapper
		 * pekar tillbaka med aria-labelledby – annars presenterar skärmläsaren
		 * en namnlös grupp.
		 */
		$group_label = in_array( $type, [ 'buttons', 'radio', 'checkboxes' ], true );
		$label_id    = $group_label && '' !== $f['label'] ? $id . '-label' : '';
		$labelledby  = '' !== $label_id ? ' aria-labelledby="' . esc_attr( $label_id ) . '"' : '';

		/*
		 * "Visa etikett" styr bara det VISUELLA. Etiketten skrivs alltid ut –
		 * annars försvinner fältets tillgängliga namn för skärmläsare, och
		 * gruppfältens aria-labelledby ovan skulle peka på ingenting.
		 */
		$label_class = 'xf-label' . ( empty( $f['show_label'] ) ? ' xf-sr-only' : '' );

		if ( 'checkbox' !== $type && '' !== $f['label'] ) {
			echo $group_label // phpcs:ignore
				? '<span class="' . esc_attr( $label_class ) . '" id="' . esc_attr( $label_id ) . '">' . esc_html( $f['label'] ) . ( $f['required'] ? '<span class="xf-req" aria-hidden="true">*</span>' : '' ) . '</span>'
				: '<label class="' . esc_attr( $label_class ) . '" for="' . esc_attr( $id ) . '">' . esc_html( $f['label'] ) . ( $f['required'] ? '<span class="xf-req" aria-hidden="true">*</span>' : '' ) . '</label>';
		}

		switch ( $type ) {
			case 'textarea':
				printf(
					'<textarea class="xf-input xf-textarea" id="%s" name="%s" rows="6"%s%s>%s</textarea>',
					esc_attr( $id ), esc_attr( $name ), $ph, $required, esc_textarea( $value ) // phpcs:ignore
				);
				break;

			case 'select':
				echo '<div class="xf-select-wrap">';
				printf( '<select class="xf-input xf-select" id="%s" name="%s"%s>', esc_attr( $id ), esc_attr( $name ), $required ); // phpcs:ignore
				if ( '' !== $f['placeholder'] ) {
					printf( '<option value=""%s>%s</option>', selected( $value, '', false ), esc_html( $f['placeholder'] ) );
				}
				foreach ( $f['choices'] as $val => $label ) {
					// 1.16.0: ett spärrat alternativ syns men går inte att välja.
					$off = self::is_disabled_choice( $f, $val ) ? ' class="is-disabled" disabled' : '';
					printf( '<option value="%s"%s%s>%s</option>', esc_attr( $val ), selected( $value, $val, false ), $off, esc_html( $label ) );
				}
				echo '</select><span class="xf-select-arrow" aria-hidden="true"></span></div>';
				break;

			case 'buttons':
			case 'radio':
				$wrapper = 'buttons' === $type ? 'xf-buttons' : 'xf-radios';
				echo '<div class="' . esc_attr( $wrapper ) . '" role="radiogroup"' . $labelledby . '>'; // phpcs:ignore
				$i = 0;
				foreach ( $f['choices'] as $val => $label ) {
					$oid = $id . '-' . $i++;
					// 1.16.0: ett spärrat alternativ syns men går inte att välja.
					$off = self::is_disabled_choice( $f, $val );
					printf(
						'<input class="xf-choice-input" type="radio" id="%s" name="%s" value="%s"%s%s%s><label class="%s" for="%s">%s</label>',
						esc_attr( $oid ), esc_attr( $name ), esc_attr( $val ),
						checked( $value, $val, false ), $required, $off ? ' disabled' : '', // phpcs:ignore
						$off ? 'xf-choice-label is-disabled' : 'xf-choice-label',
						esc_attr( $oid ), esc_html( $label )
					);
				}
				echo '</div>';
				break;

			case 'checkboxes':
				echo '<div class="xf-checks" role="group"' . $labelledby . '>'; // phpcs:ignore
				$selected = array_map( 'trim', explode( ',', $value ) );
				$i        = 0;
				foreach ( $f['choices'] as $val => $label ) {
					$oid = $id . '-' . $i++;
					// 1.16.0: ett spärrat alternativ syns men går inte att välja.
					$off = self::is_disabled_choice( $f, $val );
					printf(
						'<label class="%s" for="%s"><input class="xf-check-input" type="checkbox" id="%s" name="%s[]" value="%s"%s%s><span class="xf-check-box" aria-hidden="true"></span><span class="xf-check-text">%s</span></label>',
						$off ? 'xf-check is-disabled' : 'xf-check',
						esc_attr( $oid ), esc_attr( $oid ), esc_attr( $name ), esc_attr( $val ),
						checked( in_array( (string) $val, $selected, true ), true, false ), $off ? ' disabled' : '',
						esc_html( $label )
					);
				}
				echo '</div>';
				break;

			case 'checkbox':
				printf(
					'<label class="xf-check" for="%s"><input class="xf-check-input" type="checkbox" id="%s" name="%s" value="1"%s%s><span class="xf-check-box" aria-hidden="true"></span><span class="xf-check-text%s">%s</span></label>',
					esc_attr( $id ), esc_attr( $id ), esc_attr( $name ),
					checked( $value, '1', false ), $required, // phpcs:ignore
					empty( $f['show_label'] ) ? ' xf-sr-only' : '',
					esc_html( $f['label'] )
				);
				break;

			default:
				$input_type = in_array( $as, [ 'email', 'tel', 'number', 'date', 'url' ], true ) ? $as : 'text';

				// Rätt tangentbord på mobil och ifyllnadshjälp från webbläsaren.
				$hints = [
					'email' => ' inputmode="email" spellcheck="false"',
					'tel'   => ' inputmode="tel"',
					'url'   => ' inputmode="url" spellcheck="false"',
				][ $as ] ?? '';
				$autocomplete = $this->autocomplete_for( $f );
				if ( '' !== $autocomplete ) {
					$hints .= ' autocomplete="' . esc_attr( $autocomplete ) . '"';
				}

				// 1.12.0: telefonfält med landsväljare. Utan valet är markupen oförändrad.
				if ( 'tel' === $as && ! empty( $f['phone_country'] ) ) {
					$this->render_phone_country( $f, $id, $name, $value, $ph, $hints, $required );
					break;
				}

				printf(
					'<input class="xf-input" type="%s" id="%s" name="%s" value="%s"%s%s%s>',
					esc_attr( $input_type ), esc_attr( $id ), esc_attr( $name ), esc_attr( $value ), $ph, $hints, $required // phpcs:ignore
				);
		}

		/*
		 * Hjälptexten och felraden bär id:n så att JS kan koppla ihop dem med
		 * fältet via aria-describedby – skärmläsaren läser då upp både hjälpen
		 * och felet i samband med fältet, inte som lösryckta rader.
		 */
		if ( '' !== $f['help'] && 'heading' !== $type ) {
			echo '<p class="xf-help" id="' . esc_attr( $id . '-help' ) . '">' . esc_html( $f['help'] ) . '</p>';
		}

		echo '<p class="xf-error" id="' . esc_attr( $id . '-error' ) . '" data-xf-error="' . esc_attr( $key ) . '" role="alert"></p>';
		echo '</div>';

		return (string) ob_get_clean();
	}

	/* ---------------------------------------------------------------------
	 * REST
	 * ------------------------------------------------------------------ */

	/**
	 * Finns formuläret OCH är det publicerat? Utkast, formulär i papperskorgen
	 * och privata formulär tar varken emot token eller inskick. Annars kan
	 * vem som helst som gissar ett post-id (de är heltal) fylla ett
	 * ofärdigt formulärs inkorg och skicka mail till dess mottagare.
	 */
	private function is_published_form( int $form_id ): bool {
		return self::CPT_FORM === get_post_type( $form_id ) && 'publish' === get_post_status( $form_id );
	}

	public function register_routes(): void {
		register_rest_route( self::REST_NS, '/token', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'rest_token' ],
			'args'                => [ 'form' => [ 'required' => true ] ],
		] );

		register_rest_route( self::REST_NS, '/submit', [
			'methods'             => 'POST',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'rest_submit' ],
		] );

		register_rest_route( self::REST_NS, '/form/(?P<id>\d+)', [
			'methods'             => 'GET',
			'permission_callback' => '__return_true',
			'callback'            => [ $this, 'rest_form' ],
			'args'                => [
				'id' => [
					'required'          => true,
					'type'              => 'integer',
					'sanitize_callback' => 'absint',
				],
			],
		] );
	}

	/**
	 * get_fields() för JSON. Enda skillnaden: choices blir alltid ett
	 * objekt. En tom PHP-array serialiseras annars som [] och en lista med
	 * värdena 0, 1, 2 … som en JSON-array – frontend ska kunna lita på
	 * formen värde => etikett.
	 */
	private function public_fields( int $form_id ): array {
		$fields = $this->get_fields( $form_id );

		/*
		 * 1.14.0: utan flerstegsläge blir stegraderna rubriker även här, så att
		 * en headless-frontend byggd före 1.14.0 aldrig får se typen 'step'.
		 */
		if ( ! $this->is_multistep( $form_id, $fields ) ) {
			$fields = $this->steps_as_headings( $fields );
		}

		/*
		 * 1.16.0: samma filter som när formuläret ritas ut, i fasen
		 * 'definition' och utan sidkontext (post_id 0) – svaret är publikt
		 * och cachebart, och vet inte vilken sida frontenden visar.
		 */
		$fields = $this->filter_choices( $form_id, $fields, 0, 'definition' );

		return array_map(
			function ( array $f ): array {
				/*
				 * Spärrade alternativ (1.16.0) får en egen nyckel, och bara när
				 * det finns några – svaret för alla andra fält är oförändrat.
				 */
				$disabled = $f['disabled'] ?? [];
				unset( $f['disabled'] );
				if ( $disabled ) {
					$f['disabled_choices'] = array_values( $disabled );
				}
				$f['choices'] = (object) $f['choices'];
				// Statistikvalet är en admininställning, inte en del av formuläret.
				unset( $f['stats'] );
				// Färdigt värde för attributet ('' = inget), så att frontenden
				// inte behöver upprepa gissningen.
				$f['autocomplete'] = $this->autocomplete_for( $f );
				return $f;
			},
			$fields
		);
	}

	/**
	 * Formulärdefinitionen för en frontend som renderar formuläret själv
	 * (headless). Samma källa som shortcoden, så att fälten bara definieras
	 * på ett ställe – i wp-admin.
	 *
	 * Svaret är publikt och kan cachas av vem som helst. Därför byggs det av
	 * en uttrycklig lista och aldrig av "allt utom": mottagare, regler,
	 * avsändare, ämnesrad, lagringsval och nycklar får inte följa med, och
	 * ett fält som läggs till i byggaren i framtiden ska inte läcka av sig
	 * självt. Bara publicerade formulär svarar – ett utkast är inte klart
	 * att visas.
	 */
	public function rest_form( WP_REST_Request $request ) {
		// 1.15.0: ?lang= ger definitionen på det språket. Utan den som förut.
		return $this->in_language(
			$request->get_param( 'lang' ),
			fn() => $this->form_definition( (int) $request->get_param( 'id' ) )
		);
	}

	/** Själva definitionen – se rest_form(). */
	private function form_definition( int $form_id ) {
		if ( ! $this->is_published_form( $form_id ) ) {
			return new WP_Error( 'xf_no_form', Relativt_Form_I18n::t( 'Okänt formulär.' ), [ 'status' => 404 ] );
		}

		$turnstile = $this->turnstile_state( $form_id );
		$active    = 'active' === $turnstile['state'];
		$redirect  = trim( (string) $this->setting( $form_id, 'xf_redirect', '' ) );

		$response = [
			'id'        => $form_id,
			'title'     => html_entity_decode( wp_strip_all_tags( (string) get_the_title( $form_id ) ), ENT_QUOTES, 'UTF-8' ),
			'fields'    => $this->public_fields( $form_id ),
			// Samma kedja och samma fallbacks som renderaren och success_payload().
			'texts'     => [
				'submit'       => (string) $this->setting( $form_id, 'xf_submit_text', Relativt_Form_I18n::t( 'Skicka' ) ),
				'sending'      => (string) $this->setting( $form_id, 'xf_sending_text', Relativt_Form_I18n::t( 'Skickar…' ) ),
				'thanks_title' => (string) $this->setting( $form_id, 'xf_thanks_title', Relativt_Form_I18n::t( 'Tack!' ) ),
				'thanks_text'  => (string) $this->setting( $form_id, 'xf_thanks_text', '' ),
				'error'        => (string) $this->setting( $form_id, 'xf_error_text', Relativt_Form_I18n::t( 'Något gick fel.' ) ),
				'redirect'     => '' !== $redirect ? esc_url_raw( $redirect ) : '',
				'consent'      => wp_kses_post( (string) $this->setting( $form_id, 'xf_consent', '' ) ),
				'consent_box'  => (bool) $this->setting( $form_id, 'xf_consent_box' ),
			],
			// Efter filtret – samma texter som serverns 422-svar.
			'messages'  => $this->messages( $form_id ),
			'honeypot'  => 'xf_website',
			'turnstile' => [
				'enabled'  => $active,
				'site_key' => $active ? $turnstile['site_key'] : '',
			],
			'rest'      => rest_url( self::REST_NS . '/' ),
		];

		/*
		 * Flerstegsformulär (1.14.0). Nyckeln finns BARA när formuläret är ett,
		 * så svaret för alla andra formulär är oförändrat. Stegen anges av
		 * fälten av typen 'step' i fields; här finns det som inte hör till
		 * något enskilt fält.
		 */
		if ( $this->is_multistep( $form_id ) ) {
			$indicator = (string) $this->setting( $form_id, 'xf_step_indicator', 'bar' );
			$animation = (string) $this->setting( $form_id, 'xf_step_animation', 'slide' );

			$response['multistep'] = [
				'first_title' => trim( (string) $this->setting( $form_id, 'xf_step_first_title', '' ) ),
				'indicator'   => isset( self::STEP_INDICATORS[ $indicator ] ) ? $indicator : 'bar',
				'animation'   => isset( self::STEP_ANIMATIONS[ $animation ] ) ? $animation : 'slide',
				'counter'     => $this->step_counter( $form_id ),
				'next'        => (string) $this->setting( $form_id, 'xf_step_next_text', Relativt_Form_I18n::t( 'Nästa' ) ),
				'prev'        => (string) $this->setting( $form_id, 'xf_step_prev_text', Relativt_Form_I18n::t( 'Tillbaka' ) ),
				'next_icon'   => Relativt_Form_Icons::normalize( $this->setting( $form_id, 'xf_step_next_icon', Relativt_Form_Icons::STANDARD ) ),
				'prev_icon'   => Relativt_Form_Icons::normalize( $this->setting( $form_id, 'xf_step_prev_icon', Relativt_Form_Icons::STANDARD_LEFT ) ),
			];
		}

		return $response;
	}

	/**
	 * Färsk nonce och signerad tidsstämpel. Hämtas av JS vid första
	 * interaktionen, så att sidcachning inte serverar utgångna nonces.
	 */
	public function rest_token( WP_REST_Request $request ) {
		$form_id = (int) $request->get_param( 'form' );
		if ( ! $this->is_published_form( $form_id ) ) {
			// 1.15.0: det enda token-svaret med text i. Språket följer med anropet.
			return $this->in_language(
				$request->get_param( 'lang' ),
				static fn() => new WP_Error( 'xf_no_form', Relativt_Form_I18n::t( 'Okänt formulär.' ), [ 'status' => 404 ] )
			);
		}

		/*
		 * Token-svaret får ALDRIG cachas. En sidcache eller CDN som sparar det
		 * serverar samma nonce till alla utloggade besökare tills cachen går
		 * ut – och en nonce lever bara 12–24 timmar. Är den gammal avvisas
		 * varje inskick med "Sessionen har gått ut", och JS:ens omförsök får
		 * samma gamla svar från cachen. Inloggade märker inget, eftersom
		 * cacheprogram går förbi dem – därför syns felet aldrig vid test.
		 */
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		// LiteSpeed Cache (REST-cachen är på som standard) har ett eget API.
		do_action( 'litespeed_control_set_nocache', 'relativt-form token' );

		$ts       = time();
		$response = new WP_REST_Response( [
			'nonce' => wp_create_nonce( self::NONCE_ACTION . '_' . $form_id ),
			'ts'    => $ts,
			'sig'   => $this->sign( $form_id . '|' . $ts ),
		] );
		foreach ( self::NO_CACHE_HEADERS as $name => $value ) {
			$response->header( $name, $value );
		}
		return $response;
	}

	public function rest_submit( WP_REST_Request $request ) {
		$body    = $request->get_json_params() ?: $request->get_params();
		$body    = is_array( $body ) ? $body : [];
		$form_id = (int) ( $body['form'] ?? 0 );

		/*
		 * Sidkontext (1.16.0). Bara med "Koppla inskicket till sidan" på får
		 * $body nyckeln post_id – kontrollerad mot signaturen och mot att
		 * posten är publik, annars 0. Filtren relativt_form_errors och
		 * relativt_form_values läser den därifrån. Formulär med inställningen
		 * av får exakt samma $body som förut.
		 */
		if ( $this->post_context_enabled( $form_id ) ) {
			$body['post_id'] = $this->submitted_post_id( $form_id, $body );
		}

		/*
		 * 1.15.0: allt besökaren kan få se – spärrarnas fel, valideringsfelen,
		 * tacktexterna – tas fram på sidans språk, som JS skickar med i lang.
		 * Därefter återställs språket, så att lagringen och notismailet sker
		 * på sajtens eget språk precis som förut: mailet går till mottagaren,
		 * inte till besökaren.
		 */
		$checked = $this->in_language( $body['lang'] ?? '', fn() => $this->check_submit( $form_id, $body ) );

		if ( $checked instanceof WP_REST_Response ) {
			return $checked;
		}

		/**
		 * Lägg till eller ändra värden innan inskicket sparas och mailas (1.9.0).
		 *
		 * Ett tillägg kan här lägga till rader som inte är formulärfält, t.ex.
		 * en varukorg från `extra`. Varje rad har samma form som motorns egna:
		 * `key`, `label`, `type`, `raw`, `value`. Raderna följer sedan med i
		 * mailet, i det sparade inskicket, i CSV-exporten och i
		 * integritetsexporten. Utan lyssnare ändras ingenting.
		 *
		 * @param array<int,array<string,mixed>> $values  Validerade värden.
		 * @param int                            $form_id Formulärets id.
		 * @param array                          $body    Hela inskicket, inklusive `extra`.
		 */
		$values = (array) apply_filters( 'relativt_form_values', $checked['values'], $form_id, $body );
		$meta   = $this->collect_meta( $form_id, $body );

		$entry_id = $this->setting( $form_id, 'xf_store', true )
			? $this->store_entry( $form_id, $values, $meta )
			: 0;

		$sent = $this->send_mail( $form_id, $values, $meta );

		if ( $entry_id ) {
			update_post_meta( $entry_id, '_xf_mail_ok', $sent ? '1' : '0' );

			/*
			 * 1.18.0: cookie-samtycket, bara med inställningen på och
			 * Relativt Cookie Consent på sajten. Eget metafält, inte i $meta –
			 * mailet, webhooken och relativt_form_submitted är oförändrade.
			 */
			$cookie_consent = $this->cookie_consent_record( $form_id );
			if ( null !== $cookie_consent ) {
				update_post_meta( $entry_id, self::COOKIE_CONSENT_META, $cookie_consent );
			}
		}

		if ( ! $sent && ! $entry_id ) {
			return $this->fail( $checked['error'], 500, [ 'code' => 'mail' ] );
		}

		/**
		 * Efter ett lyckat inskick: sparat, mailat eller båda (1.9.0).
		 *
		 * @param int   $form_id  Formulärets id.
		 * @param array $values   Värdena som sparades och mailades.
		 * @param array $meta     Metadata (sida, kanal, UTM …).
		 * @param int   $entry_id Det sparade inskickets id, 0 om lagring är av.
		 * @param bool  $sent     Om mailet gick iväg.
		 */
		do_action( 'relativt_form_submitted', $form_id, $values, $meta, (int) $entry_id, (bool) $sent );

		/*
		 * Webhook (1.17.0): sist, efter lagring, mail och åtgärden ovan. Gör
		 * ingenting för formulär utan webhook. Själva anropet görs efter att
		 * svaret skickats, så det fördröjer inte besökaren och ett fel där
		 * når aldrig besökaren.
		 */
		if ( class_exists( 'Relativt_Form_Webhook', false ) ) {
			Relativt_Form_Webhook::instance()->queue( $form_id, $values, $meta, (int) $entry_id );
		}

		return new WP_REST_Response( $checked['success'], 200 );
	}

	/**
	 * Spärrarna och valideringen – allt i ett inskick som kan svara besökaren
	 * med text. Körs på sidans språk (se rest_submit()).
	 *
	 * @return WP_REST_Response|array{values:array,success:array,error:string}
	 *         Ett färdigt svar om inskicket stoppas, annars de validerade
	 *         värdena tillsammans med texterna som behövs efter att språket
	 *         återställts: svaret vid lyckat inskick och felet om varken
	 *         lagring eller mail går igenom.
	 */
	private function check_submit( int $form_id, array $body ) {
		$msg = $this->messages( $form_id );

		if ( ! $this->is_published_form( $form_id ) ) {
			return $this->fail( Relativt_Form_I18n::t( 'Okänt formulär.' ), 404 );
		}

		// 1. Honungsfälla.
		if ( '' !== trim( (string) ( $body['xf_website'] ?? '' ) ) ) {
			return $this->fake_success( $form_id );
		}

		// 2. Nonce.
		$nonce = (string) ( $body['nonce'] ?? '' );
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION . '_' . $form_id ) ) {
			return $this->fail( $msg['nonce'], 403, [ 'code' => 'nonce' ] );
		}

		// 3. Tidsspärr – signerad så den inte kan förfalskas.
		$ts  = (int) ( $body['ts'] ?? 0 );
		$sig = (string) ( $body['sig'] ?? '' );
		if ( ! hash_equals( $this->sign( $form_id . '|' . $ts ), $sig ) ) {
			return $this->fail( Relativt_Form_I18n::t( 'Ogiltig begäran.' ), 400, [ 'code' => 'sig' ] );
		}

		/*
		 * För snabbt inskick. I 1.0 svarade den här spärren med fejkad succé,
		 * som honungsfällan – men det åt riktiga inskick: token hämtas vid
		 * första fokus, och en besökare med autofyll fyller allt på en sekund
		 * och klickar Skicka. Då försvann leadet SPÅRLÖST, med "Tack!" på
		 * skärmen. Nu svarar spärren med ett mjukt fel som JS tyst gör om
		 * efter väntetiden – besökaren märker ingenting, medan en bot som
		 * postar direkt mot REST-rutten får ett fel i stället för en succé.
		 */
		$elapsed = time() - $ts;
		if ( $elapsed < self::MIN_SECONDS ) {
			return $this->fail( $msg['toofast'], 425, [
				'code'        => 'toofast',
				'retry_after' => max( 1, self::MIN_SECONDS - $elapsed ),
			] );
		}

		// 4. Frekvensspärr.
		if ( $this->rate_limited() ) {
			return $this->fail( $msg['rate'], 429, [ 'code' => 'rate' ] );
		}

		/*
		 * 5. Turnstile. Medvetet EFTER spärrarna ovan: en Turnstile-token kan
		 * bara verifieras en gång. Låg kontrollen före tidsspärren skulle
		 * siteverify bränna token på ett toofast-svar, och JS:ens tysta
		 * omsändning skulle då falla på Turnstile i stället för att gå
		 * igenom. Samma sak för nonce: ett nytt token-försök ska inte kosta
		 * besökaren en ny säkerhetskontroll.
		 */
		if ( 'active' === $this->turnstile_state( $form_id )['state'] ) {
			$token = '';
			foreach ( [ 'turnstile', 'cf-turnstile-response' ] as $name ) {
				$token = trim( (string) ( $body[ $name ] ?? '' ) );
				if ( '' !== $token ) {
					break;
				}
			}
			if ( ! $this->verify_turnstile( $token ) ) {
				return $this->fail( $msg['turnstile'], 403, [ 'code' => 'turnstile' ] );
			}
		}

		// 6. Validering.
		$raw    = is_array( $body['fields'] ?? null ) ? $body['fields'] : [];
		$result = $this->validate( $form_id, $raw, (int) ( $body['post_id'] ?? 0 ) );

		/**
		 * Egna valideringsfel, för tillägg som bygger på motorn (1.9.0).
		 *
		 * Nyckeln är fältets nyckel, eller valfri annan nyckel för ett fel
		 * som inte hör till ett fält – det visas då under formuläret.
		 * Utan lyssnare ändras ingenting.
		 *
		 * @param array<string,string> $errors  Fel från motorns egen validering.
		 * @param int                  $form_id Formulärets id.
		 * @param array                $body    Hela inskicket, inklusive `extra`.
		 */
		$result['errors'] = (array) apply_filters( 'relativt_form_errors', $result['errors'], $form_id, $body );

		if ( $result['errors'] ) {
			return new WP_REST_Response( [ 'ok' => false, 'errors' => $result['errors'] ], 422 );
		}

		if ( $this->setting( $form_id, 'xf_consent_box' ) && empty( $body['xf_consent'] ) ) {
			return new WP_REST_Response( [ 'ok' => false, 'errors' => [ 'xf_consent' => $msg['consent'] ] ], 422 );
		}

		return [
			'values'  => $result['values'],
			'success' => $this->success_payload( $form_id ),
			'error'   => (string) $this->setting( $form_id, 'xf_error_text', Relativt_Form_I18n::t( 'Något gick fel.' ) ),
		];
	}

	/**
	 * Svaret vid lyckat inskick. Är en tack-sida angiven följer adressen med,
	 * och JS skickar besökaren dit i stället för att visa tack-rutan.
	 */
	private function success_payload( int $form_id ): array {
		$payload = [
			'ok'    => true,
			'title' => (string) $this->setting( $form_id, 'xf_thanks_title', Relativt_Form_I18n::t( 'Tack!' ) ),
			'text'  => (string) $this->setting( $form_id, 'xf_thanks_text', '' ),
		];

		$redirect = trim( (string) $this->setting( $form_id, 'xf_redirect', '' ) );
		if ( '' !== $redirect ) {
			$payload['redirect'] = esc_url_raw( $redirect );
		}

		return $payload;
	}

	private function fail( string $message, int $status, array $extra = [] ): WP_REST_Response {
		return new WP_REST_Response( array_merge( [ 'ok' => false, 'message' => $message ], $extra ), $status );
	}

	/**
	 * Bottar ska tro att det gick bra – samma svar som ett riktigt inskick,
	 * inklusive eventuell tack-sida, så svaren inte går att skilja åt.
	 */
	private function fake_success( int $form_id ): WP_REST_Response {
		return new WP_REST_Response( $this->success_payload( $form_id ), 200 );
	}

	private function sign( string $payload ): string {
		return hash_hmac( 'sha256', $payload, wp_salt( 'relativt_form' ) );
	}

	/* ---------------------------------------------------------------------
	 * Turnstile
	 * ------------------------------------------------------------------ */

	/**
	 * Är Turnstile på för formuläret, och går det att använda?
	 *
	 * 'off'     – formuläret kräver det inte (standard, och alla formulär
	 *             sparade före 1.4.0).
	 * 'missing' – kryssat, men en nyckel saknas. Formuläret skickas då UTAN
	 *             Turnstile: hellre ett formulär utan extra skydd än ett som
	 *             inte går att skicka. Admin-notisen säger vad som saknas.
	 * 'active'  – kryssat och båda nycklarna finns.
	 *
	 * @return array{state:string,site_key:string,secret:string,missing:array<int,string>}
	 */
	private function turnstile_state( int $form_id ): array {
		$out = [ 'state' => 'off', 'site_key' => '', 'secret' => '', 'missing' => [] ];

		if ( ! $this->setting( $form_id, 'xf_turnstile' ) ) {
			return $out;
		}

		$keys = $this->turnstile_keys();

		$out['site_key'] = (string) $keys['site_key'];
		$out['secret']   = (string) $keys['secret'];

		if ( '' === $out['site_key'] ) {
			$out['missing'][] = 'site key';
		}
		if ( '' === $out['secret'] ) {
			$out['missing'][] = 'secret key';
		}

		$out['state'] = $out['missing'] ? 'missing' : 'active';
		return $out;
	}

	/**
	 * Verifierar en token mot Cloudflare.
	 *
	 * Ett uttryckligt svar från Cloudflare avgör alltid: success:false =
	 * avslag. Går Cloudflare däremot inte att NÅ – nätverksfel, timeout,
	 * 5xx, svar som inte är JSON – släpps inskicket igenom (fail open).
	 * Skälet: det felet kan en angripare inte framkalla, det är servern som
	 * pratar med Cloudflare. Det uppstår vid ett riktigt avbrott eller när
	 * webbhotellet spärrar utgående trafik, och då vore ett stängt formulär
	 * värre än ett formulär med 1.3.0:s skydd (honungsfälla, tidsspärr,
	 * frekvensspärr, länkspärr) – leads som tyst uteblir märks inte förrän
	 * kunden undrar. Felet loggas och syns som admin-notis tills en
	 * verifiering går igenom igen.
	 */
	private function verify_turnstile( string $token ): bool {
		// Tom eller orimligt lång token behöver inte fråga Cloudflare. 2048 är Cloudflares max.
		if ( '' === $token || strlen( $token ) > 2048 ) {
			return false;
		}

		$args = [ 'secret' => $this->turnstile_keys()['secret'], 'response' => $token ];
		$ip   = $this->client_ip();
		if ( '' !== $ip ) {
			$args['remoteip'] = $ip;
		}

		$response = wp_remote_post( self::TURNSTILE_VERIFY, [ 'timeout' => 5, 'body' => $args ] );

		$data = is_wp_error( $response ) ? null : json_decode( (string) wp_remote_retrieve_body( $response ), true );

		if ( ! is_array( $data ) || ! is_bool( $data['success'] ?? null ) ) {
			$why = is_wp_error( $response )
				? $response->get_error_message()
				: 'HTTP ' . wp_remote_retrieve_response_code( $response ) . ' utan giltigt JSON-svar';
			error_log( 'Relativt Formulär: Turnstile siteverify kunde inte nås (' . $why . '). Inskicket släpptes igenom utan Turnstile-kontroll.' ); // phpcs:ignore
			set_transient( self::TURNSTILE_ISSUE, [ 'kind' => 'unreachable', 'time' => time() ], DAY_IN_SECONDS );
			return true;
		}

		if ( true === $data['success'] ) {
			if ( get_transient( self::TURNSTILE_ISSUE ) ) {
				delete_transient( self::TURNSTILE_ISSUE );
			}
			return true;
		}

		/*
		 * Fel secret avvisar VARJE inskick – det är en felinställning, inte
		 * en bot, och måste synas för redaktören i stället för att bara se
		 * ut som att besökarna slutat höra av sig.
		 */
		$codes = is_array( $data['error-codes'] ?? null ) ? $data['error-codes'] : [];
		if ( array_intersect( [ 'missing-input-secret', 'invalid-input-secret' ], $codes ) ) {
			error_log( 'Relativt Formulär: Cloudflare avvisade Turnstile-secret (' . implode( ', ', $codes ) . '). Kontrollera nyckeln under Formulär → Standardvärden eller i wp-config.php.' ); // phpcs:ignore
			set_transient( self::TURNSTILE_ISSUE, [ 'kind' => 'secret', 'time' => time() ], DAY_IN_SECONDS );
		}

		return false;
	}

	/** Nycklarna, med wp-config.php-konstanterna före databasen. Se Relativt_Form_Settings. */
	private function turnstile_keys(): array {
		return class_exists( 'Relativt_Form_Settings', false )
			? Relativt_Form_Settings::turnstile_keys()
			: [ 'site_key' => '', 'secret' => '' ];
	}

	/**
	 * Cloudflare vill ha api.js laddad med async och defer. Läggs på via
	 * filtret i stället för wp_enqueue_script:s strategy-argument, som
	 * först finns i WordPress 6.3 – pluginet kräver 6.0.
	 */
	public function turnstile_script_tag( $tag, $handle ) {
		if ( 'relativt-formular-turnstile' !== $handle || ! is_string( $tag ) || str_contains( $tag, ' async' ) ) {
			return $tag;
		}
		return str_replace( ' src=', ' async defer src=', $tag );
	}

	private function rate_limited(): bool {
		$ip = $this->client_ip();
		if ( '' === $ip ) {
			return false;
		}
		$key   = 'xf_rl_' . md5( $ip );
		$count = (int) get_transient( $key );
		if ( $count >= self::RATE_LIMIT ) {
			return true;
		}
		set_transient( $key, $count + 1, self::RATE_WINDOW );
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Validering
	 * ------------------------------------------------------------------ */

	/**
	 * Validerar och sanerar. Fält som är dolda av sitt villkor valideras inte
	 * och tas inte med i resultatet.
	 *
	 * @return array{values:array<int,array>,errors:array<string,string>}
	 */
	public function validate( int $form_id, array $raw, int $post_id = 0 ): array {
		/*
		 * 1.16.0: alternativen valideras mot samma filtrerade lista som
		 * formuläret ritades ut med – för posten inskicket kom från, och
		 * som den ser ut NU. En cachad sida kan visa en inaktuell lista; det
		 * är det här som avgör. Utan lyssnare är fälten orörda.
		 */
		$fields  = $this->filter_choices( $form_id, $this->get_fields( $form_id ), $post_id, 'validate' );
		$msg     = $this->all_messages( $form_id );
		$flat    = [];
		$errors  = [];
		$values  = [];

		/*
		 * Första passet: platt karta av inskickade värden för villkorstesterna.
		 * Både det tekniska värdet och den synliga etiketten sparas, eftersom
		 * kunden i wp-admin skriver det den SER ("Kandidat") minst lika ofta
		 * som det som ligger bakom ("kandidat").
		 */
		foreach ( $fields as $f ) {
			if ( '' === $f['key'] ) {
				continue;
			}
			$submitted         = $this->flatten( $raw[ $f['key'] ] ?? '' );
			$flat[ $f['key'] ] = [ $submitted, $f['choices'][ $submitted ] ?? $submitted ];
		}

		// Flerstegsformulär (1.14.0): fälten i ett överhoppat steg hoppas över.
		$gates = $this->step_gates( $form_id, $fields );

		foreach ( $fields as $f ) {
			$key = $f['key'];
			if ( in_array( $f['type'], self::STATIC_TYPES, true ) || '' === $key ) {
				continue;
			}

			// Villkor – dolda fält hoppas över helt.
			if ( '' !== $f['cond_field'] ) {
				if ( ! $this->matches_any( $flat[ $f['cond_field'] ] ?? [], $f['cond_value'] ) ) {
					continue;
				}
			}
			if ( ! $this->gate_open( $gates, $key, $flat ) ) {
				continue;
			}

			// Bekräftelser kontrolleras efter alla andra fält och sparas aldrig.
			if ( 'confirm' === $f['type'] ) {
				continue;
			}

			$value = $raw[ $key ] ?? '';
			$type  = $f['type'];

			// Sanering per typ.
			if ( in_array( $type, [ 'checkboxes' ], true ) ) {
				$value = is_array( $value ) ? array_map( 'sanitize_text_field', $value ) : [];
				$value = array_values( array_intersect( $value, array_keys( $f['choices'] ) ) );
				// 1.16.0: okända värden rensas som förut, men ett spärrat alternativ är ett fel.
				if ( array_filter( $value, fn( $v ) => self::is_disabled_choice( $f, $v ) ) ) {
					$errors[ $key ] = $msg['choice_disabled'];
					continue;
				}
				$store = implode( ', ', array_map( fn( $v ) => $f['choices'][ $v ] ?? $v, $value ) );
			} elseif ( 'textarea' === $type ) {
				$store = sanitize_textarea_field( (string) $this->flatten( $value ) );
				$store = mb_substr( $store, 0, 5000 );
			} elseif ( 'email' === $type ) {
				$store = sanitize_email( (string) $this->flatten( $value ) );
			} elseif ( in_array( $type, self::CHOICE_TYPES, true ) ) {
				$store = (string) $this->flatten( $value );
				if ( '' !== $store && ! isset( $f['choices'][ $store ] ) ) {
					$errors[ $key ] = $msg['choice'];
					continue;
				}
				// 1.16.0: alternativet finns men är spärrat, t.ex. fullbokat sedan sidan cachades.
				if ( '' !== $store && self::is_disabled_choice( $f, $store ) ) {
					$errors[ $key ] = $msg['choice_disabled'];
					continue;
				}
				$store = '' !== $store ? ( $f['choices'][ $store ] ?? $store ) : '';
			} elseif ( 'checkbox' === $type ) {
				$store = ! empty( $value ) ? 'Ja' : 'Nej';
			} else {
				$store = sanitize_text_field( (string) $this->flatten( $value ) );
				$store = mb_substr( $store, 0, 500 );
			}

			$empty = is_array( $value ) ? ! $value : ( '' === trim( (string) $store ) );
			if ( 'checkbox' === $type ) {
				$empty = empty( $raw[ $key ] );
			}

			if ( $f['required'] && $empty ) {
				$errors[ $key ] = $msg['required'];
				continue;
			}

			if ( ! $empty ) {
				if ( 'email' === $type && ! $this->valid_email( $store ) ) {
					$errors[ $key ] = $msg['email'];
					continue;
				}
				if ( 'tel' === $type ) {
					$normalized = $this->normalize_phone( $store );
					if ( null === $normalized ) {
						$errors[ $key ] = $msg['tel'];
						continue;
					}
					// Sparas normaliserat så numret går att ringa rakt ur mailet.
					$store = $normalized;
				}
				if ( 'number' === $type && ! is_numeric( $store ) ) {
					$errors[ $key ] = $msg['number'];
					continue;
				}
				if ( 'url' === $type ) {
					$normalized = $this->normalize_url( $store );
					if ( null === $normalized ) {
						$errors[ $key ] = $msg['url'];
						continue;
					}
					// Sparas normaliserat (med schema) så länken går att klicka
					// på rakt ur mailet – inte bara i wp-admin.
					$store = $normalized;
				}
				// Formatet räcker inte: 2026-13-45 matchar regexen. checkdate()
				// avgör om datumet faktiskt finns i kalendern.
				if ( 'date' === $type ) {
					$is_date = preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $store, $dm )
						&& checkdate( (int) $dm[2], (int) $dm[3], (int) $dm[1] );
					if ( ! $is_date ) {
						$errors[ $key ] = $msg['date'];
						continue;
					}
				}
				/*
				 * Länkspärren. Länkspam är den vanligaste sortens skräp som tar
				 * sig förbi honungsfälla och tidsspärr – ett riktigt B2B-ärende
				 * innehåller sällan mer än någon enstaka länk. Speglas i JS.
				 */
				if ( 'textarea' === $type ) {
					$max_links = (int) apply_filters( 'relativt_form_max_links', self::MAX_LINKS );
					if ( $max_links > 0 && preg_match_all( '/https?:\/\/|www\./i', $store ) > $max_links ) {
						$errors[ $key ] = $msg['links'];
						continue;
					}
				}
			}

			$values[] = [
				'key'   => $key,
				'label' => $f['label'],
				'type'  => $type,
				'value' => $store,
				'raw'   => is_array( $value ) ? implode( ', ', $value ) : (string) $this->flatten( $value ),
			];
		}

		$errors += $this->validate_confirms( $fields, $raw, $flat, $errors, $gates, $form_id );

		return [ 'values' => $values, 'errors' => $errors ];
	}

	/**
	 * Bekräftelsefälten (1.13.0). Körs sist, så att originalet redan är
	 * kontrollerat oavsett ordningen i formuläret. Har originalet ett eget fel
	 * – eller är det dolt av sitt villkor – säger bekräftelsen ingenting:
	 * besökaren ska rätta en sak i taget. Speglas i JS.
	 *
	 * @param array<int,array<string,mixed>> $fields
	 * @param array<string,string>           $errors Felen hittills.
	 * @param array<string,array>            $gates  Stegvillkoren ur step_gates() (1.14.0).
	 * @param int                            $form_id Formulärets id, till relativt_form_messages (1.15.0).
	 * @return array<string,string> Felen för bekräftelsefälten.
	 */
	private function validate_confirms( array $fields, array $raw, array $flat, array $errors, array $gates = [], int $form_id = 0 ): array {
		$msg    = $this->messages( $form_id );
		$by_key = array_column( $fields, null, 'key' );
		$out    = [];

		foreach ( $fields as $f ) {
			if ( 'confirm' !== $f['type'] || '' === $f['confirm_type'] || '' === $f['key'] ) {
				continue;
			}
			$target = $by_key[ $f['confirm'] ] ?? null;
			if ( ! $target || isset( $errors[ $target['key'] ] ) ) {
				continue;
			}
			if ( '' !== $f['cond_field'] && ! $this->matches_any( $flat[ $f['cond_field'] ] ?? [], $f['cond_value'] ) ) {
				continue;
			}
			if ( '' !== $target['cond_field'] && ! $this->matches_any( $flat[ $target['cond_field'] ] ?? [], $target['cond_value'] ) ) {
				continue;
			}
			if ( ! $this->gate_open( $gates, $f['key'], $flat ) || ! $this->gate_open( $gates, $target['key'], $flat ) ) {
				continue;
			}

			$expected = $this->confirm_key( $f['confirm_type'], $this->flatten( $raw[ $target['key'] ] ?? '' ) );
			$given    = $this->confirm_key( $f['confirm_type'], $this->flatten( $raw[ $f['key'] ] ?? '' ) );

			if ( '' === $given && '' !== $expected ) {
				$out[ $f['key'] ] = $msg['required'];
			} elseif ( $given !== $expected ) {
				$out[ $f['key'] ] = $msg['confirm'];
			}
		}

		return $out;
	}

	/**
	 * Det två värden jämförs som i ett bekräftelsefält. Mellanrum i början
	 * och slutet räknas inte, och flera mellanrum i rad räknas som ett.
	 * E-post jämförs utan skillnad på versaler, telefonnummer och webbadresser
	 * i normaliserad form (070-123 45 67 = +46701234567). Övrigt jämförs
	 * exakt. Speglar confirmKey() i relativt-formular.js.
	 */
	public function confirm_key( string $type, string $value ): string {
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( '' === $value ) {
			return '';
		}

		switch ( $type ) {
			case 'email':
				return mb_strtolower( $value, 'UTF-8' );
			case 'tel':
				return $this->normalize_phone( $value ) ?? $value;
			case 'url':
				return $this->normalize_url( $value ) ?? $value;
			default:
				return $value;
		}
	}

	/* ---------------------------------------------------------------------
	 * E-post och telefon
	 *
	 * Reglerna finns i identisk form i relativt-formular.js. Ändras den ena MÅSTE
	 * den andra ändras – annars säger webbläsaren en sak och servern en annan.
	 * ------------------------------------------------------------------ */

	/**
	 * Strängare än is_email(): fångar också sådant WordPress släpper igenom,
	 * som dubbla punkter, punkt intill snabel-a och toppdomäner på en bokstav.
	 */
	public function valid_email( string $email ): bool {
		$email = trim( $email );

		/*
		 * Svenska IDN-domäner (räksmörgås.se) skrivs med å ä ö men lagras som
		 * punycode. Översätt domändelen innan is_email() får se den, annars
		 * avvisas en fullt fungerande adress.
		 */
		if ( preg_match( '/[^\x00-\x7F]/', $email ) && function_exists( 'idn_to_ascii' ) ) {
			$at = strrpos( $email, '@' );
			if ( false !== $at ) {
				$ascii = idn_to_ascii( substr( $email, $at + 1 ), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46 );
				if ( $ascii ) {
					$email = substr( $email, 0, $at + 1 ) . $ascii;
				}
			}
		}

		if ( ! is_email( $email ) ) {
			return false;
		}
		if ( str_contains( $email, '..' ) || str_contains( $email, '.@' ) || str_contains( $email, '@.' ) ) {
			return false;
		}

		$domain = substr( strrchr( $email, '@' ) ?: '', 1 );
		if ( ! str_contains( $domain, '.' ) ) {
			return false;
		}

		$tld = substr( strrchr( $domain, '.' ) ?: '', 1 );
		return (bool) preg_match( '/^[a-z]{2,}$/i', $tld );
	}

	/**
	 * Normaliserar ett telefonnummer och returnerar null om det inte kan vara
	 * ett riktigt nummer. Svenska format i första hand, men internationella
	 * nummer släpps igenom – formulär kan ta emot avsändare utanför Sverige.
	 *
	 * Godkänner   070-123 45 67 · 0701234567 · +46 70 123 45 67 · +46(0)70…
	 *             0046701234567 · 08-12 34 56 · 701234567 · +44 20 7946 0958
	 * Avvisar     bokstäver · för få eller för många siffror · 0000000000
	 */
	public function normalize_phone( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		// Bara siffror kvar, plus minnet av ett inledande plus.
		$plus   = str_starts_with( $raw, '+' );
		$digits = preg_replace( '/\D+/', '', $raw ) ?? '';

		if ( '' === $digits ) {
			return null;
		}

		// 0046… är samma sak som +46…
		if ( ! $plus && str_starts_with( $digits, '00' ) ) {
			$plus   = true;
			$digits = substr( $digits, 2 );
		}

		if ( $plus ) {
			if ( str_starts_with( $digits, '46' ) ) {
				// Svenskt nummer i internationell form. Både +4670… och +46(0)70…
				$national = '0' . ltrim( substr( $digits, 2 ), '0' );
				return $this->valid_national( $national ) ? $national : null;
			}

			// Landsnummer börjar aldrig med noll. Utan den kontrollen tolkas
			// t.ex. 0000000000 som "+00000000" och släpps igenom.
			if ( str_starts_with( $digits, '0' ) ) {
				return null;
			}

			$length = strlen( $digits );
			return ( $length >= 8 && $length <= 15 ) ? '+' . $digits : null;
		}

		if ( str_starts_with( $digits, '0' ) ) {
			return $this->valid_national( $digits ) ? $digits : null;
		}

		// Mobilnummer utan inledande nolla, t.ex. "701234567".
		if ( 9 === strlen( $digits ) && str_starts_with( $digits, '7' ) ) {
			return '0' . $digits;
		}

		return null;
	}

	/** Svenskt nummer med inledande nolla: 8–12 siffror, inte samma siffra rakt igenom. */
	private function valid_national( string $digits ): bool {
		$length = strlen( $digits );
		if ( $length < 8 || $length > 12 ) {
			return false;
		}
		return ! preg_match( '/^(\d)\1+$/', $digits );
	}

	/**
	 * Normaliserar en webbadress och returnerar null om värdet inte kan vara
	 * en URL. Saknas schemat (någon skriver "linkedin.com/in/namn" i stället
	 * för "https://linkedin.com/in/namn") läggs https:// på i första hand –
	 * annars sparas en trasig relativ länk som inte går att klicka på i
	 * mailet.
	 *
	 * SPEGLAS av normalizeUrl() i relativt-formular.js. Ändras den ena MÅSTE
	 * den andra ändras.
	 */
	public function normalize_url( string $raw ): ?string {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return null;
		}

		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#i', $raw ) ) {
			$raw = 'https://' . ltrim( $raw, '/' );
		}

		$url = esc_url_raw( $raw );
		if ( '' === $url ) {
			return null;
		}

		$host = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $host || ! str_contains( $host, '.' ) ) {
			return null;
		}

		return $url;
	}

	private function flatten( $value ): string {
		if ( is_array( $value ) ) {
			return implode( ', ', array_map( 'strval', $value ) );
		}
		return is_scalar( $value ) ? (string) $value : '';
	}

	/** Villkorsjämförelse. Tomt villkorsvärde = fältet måste bara ha ett värde. */
	private function matches( string $actual, string $expected ): bool {
		if ( '' === trim( $expected ) ) {
			return '' !== trim( $actual );
		}
		foreach ( array_map( 'trim', explode( ',', $expected ) ) as $candidate ) {
			if ( '' !== $candidate && 0 === strcasecmp( trim( $actual ), $candidate ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Som matches(), men testar flera kandidater – typiskt det tekniska värdet
	 * och den synliga etiketten för samma val.
	 *
	 * @param array<int,string> $candidates
	 */
	private function matches_any( array $candidates, string $expected ): bool {
		if ( ! $candidates ) {
			return false;
		}
		if ( '' === trim( $expected ) ) {
			return '' !== trim( (string) $candidates[0] );
		}
		foreach ( array_unique( $candidates ) as $candidate ) {
			if ( $this->matches( (string) $candidate, $expected ) ) {
				return true;
			}
		}
		return false;
	}

	/* ---------------------------------------------------------------------
	 * Metadata och UTM
	 * ------------------------------------------------------------------ */

	/**
	 * Svenska etiketter för metadatan. Delas av mailet, adminvyn och
	 * CSV-exporten så att samma sak alltid heter samma sak.
	 */
	public function meta_labels(): array {
		return [
			'date'     => 'Datum',
			'time'     => 'Tid',
			'page'     => 'Skickat från',
			// 1.16.0: bara i inskick med sidkontext; annars saknas nycklarna och raderna hoppas över.
			'post_title' => 'Sidtitel',
			'post_id'    => 'Post-ID',
			'landing'  => 'Landningssida',
			'referrer' => 'Hänvisande sida',
			'consent'  => 'Samtycke',
			'ip'       => 'IP-adress',
			'ua'       => 'Webbläsare',
		];
	}

	/** Svenska etiketter för kampanjparametrarna. */
	public function utm_labels(): array {
		return [
			'utm_source'   => 'Kampanjkälla',
			'utm_medium'   => 'Kanal',
			'utm_campaign' => 'Kampanj',
			'utm_term'     => 'Sökord',
			'utm_content'  => 'Annonsvariant',
			'gclid'        => 'Google Ads-klick',
			'fbclid'       => 'Facebook-klick',
		];
	}

	public function meta_label( string $key ): string {
		return $this->meta_labels()[ $key ] ?? $this->utm_labels()[ $key ] ?? $key;
	}

	private function collect_meta( int $form_id, array $body ): array {
		$utm_keys = [ 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'gclid', 'fbclid' ];
		$utm      = [];

		foreach ( $utm_keys as $k ) {
			$v = sanitize_text_field( (string) ( $body['utm'][ $k ] ?? '' ) );
			if ( '' !== $v ) {
				$utm[ $k ] = mb_substr( $v, 0, 200 );
			}
		}

		/*
		 * current_time() = sajtens tidszon under Inställningar → Allmänt.
		 * Visar stämplarna fel klockslag står sajten kvar på UTC – det är
		 * en sajtinställning, inte något pluginet ska tycka om (README har
		 * felsökningen). Datumet i mail och vyer ska stämma med vad kunden
		 * ser i resten av wp-admin.
		 */
		return [
			'date'     => current_time( 'Y-m-d' ),
			'time'     => current_time( 'H:i' ),
			'page'     => esc_url_raw( (string) ( $body['page'] ?? '' ) ),
			'landing'  => esc_url_raw( (string) ( $body['utm']['landing'] ?? '' ) ),
			'referrer' => esc_url_raw( (string) ( $body['utm']['referrer'] ?? '' ) ),
			'ua'       => mb_substr( sanitize_text_field( (string) ( $_SERVER['HTTP_USER_AGENT'] ?? '' ) ), 0, 300 ),
			'consent'  => $this->consent_record( $form_id, $body ),
			'ip'       => $this->setting( $form_id, 'xf_log_ip', false ) ? $this->client_ip() : '',
			'utm'      => $utm,
		] + $this->post_meta( (int) ( $body['post_id'] ?? 0 ) );
	}

	/**
	 * Sidans titel och post-ID för metadatan (1.16.0). Bara när inskicket
	 * har en post – annars inga nycklar alls, så att mailet, det sparade
	 * inskicket och CSV-exporten är oförändrade. Titeln läses på servern,
	 * aldrig ur inskicket.
	 *
	 * @return array{post_title?:string,post_id?:int}
	 */
	private function post_meta( int $post_id ): array {
		if ( $post_id <= 0 ) {
			return [];
		}
		return [
			'post_title' => html_entity_decode( wp_strip_all_tags( (string) get_the_title( $post_id ) ), ENT_QUOTES, 'UTF-8' ),
			'post_id'    => $post_id,
		];
	}

	/**
	 * Beviset för samtyckesrutan: att den kryssades i och vilken text som
	 * gällde. Tidpunkten står redan i inskickets datum och tid. Tomt när
	 * formuläret inte har någon ruta – då är samtyckestexten bara
	 * information, och inget samtycke har inhämtats.
	 */
	private function consent_record( int $form_id, array $body ): string {
		if ( ! $this->setting( $form_id, 'xf_consent_box' ) || empty( $body['xf_consent'] ) ) {
			return '';
		}

		$text = trim( (string) preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) $this->setting( $form_id, 'xf_consent', '' ) ) ) );

		return '' !== $text ? 'Godkänt: ' . mb_substr( $text, 0, 500 ) : 'Godkänt';
	}

	/* ---------------------------------------------------------------------
	 * Cookie-samtycket i inskicket (1.18.0)
	 *
	 * Vad besökaren valt i Relativt Cookie Consent när formuläret skickades:
	 * statistik och marknadsföring, var för sig godkänt, nekat eller inget
	 * val. Läses på servern ur samtyckeskakan i själva inskicket – /submit
	 * är ett POST-anrop och cachas inte, så det är besökarens egen kaka.
	 *
	 * Av som standard, per formulär ("Spara besökarens cookie-samtycke"
	 * under Lagring, som bara visas med Relativt Cookie Consent). Utan
	 * inställningen eller utan cookie-pluginet sparas ingenting, och då syns
	 * inget i vyn, CSV:n eller integritetsexporten heller: allt där styrs av
	 * om inskicket har metafältet.
	 * ------------------------------------------------------------------ */

	/**
	 * Är "Spara besökarens cookie-samtycke" på, och Relativt Cookie Consent
	 * aktivt? Av som standard: ett formulär som inte slår på inställningen
	 * sparar exakt samma data som i 1.17.0.
	 */
	public function cookie_consent_enabled( int $form_id ): bool {
		return defined( 'RCC_VERSION' ) && (bool) $this->setting( $form_id, 'xf_cookie_consent', false );
	}

	/**
	 * Samtycket som ska sparas med inskicket, eller null om inget ska sparas.
	 *
	 * Inget sparas när
	 *  - Relativt Cookie Consent inte är aktivt på sajten,
	 *  - formulärets inställning "Spara besökarens cookie-samtycke" är av
	 *    (standard),
	 *  - inskicket kommer från en annan domän (headless): samtyckeskakan hör
	 *    till WordPress-domänen och följer inte med, och "inget val" vore då
	 *    fel – frontend har sitt eget samtyckesverktyg,
	 *  - filtret relativt_form_store_cookie_consent svarar false.
	 *
	 * @return array{statistics:string,marketing:string}|null
	 */
	public function cookie_consent_record( int $form_id ): ?array {
		if ( ! $this->cookie_consent_enabled( $form_id ) ) {
			return null;
		}

		/**
		 * Spara besökarens cookie-samtycke med inskicket (1.18.0).
		 *
		 * Standard: ja, utom när inskicket kommer från en annan domän än
		 * sajtens (headless). Körs bara när Relativt Cookie Consent är aktivt
		 * och formulärets inställning är på.
		 *
		 * @param bool $store   Om samtycket ska sparas.
		 * @param int  $form_id Formulärets id.
		 */
		if ( ! apply_filters( 'relativt_form_store_cookie_consent', $this->same_origin_request(), $form_id ) ) {
			return null;
		}

		$consent = $this->read_cookie_consent();
		$out     = [];
		foreach ( array_keys( self::COOKIE_CONSENT_CATEGORIES ) as $category ) {
			$out[ $category ] = null === $consent ? 'none' : ( ! empty( $consent[ $category ] ) ? 'granted' : 'denied' );
		}

		return $out;
	}

	/**
	 * Samtycket i Relativt Cookie Consent, eller null om besökaren inte gjort
	 * ett val för sajtens nuvarande samtyckesversion.
	 *
	 * I första hand cookie-pluginets egen rcc_get_consent() (1.4.0+), som
	 * vet hur kakan ska tolkas. Äldre versioner av cookie-pluginet saknar
	 * den, och då läses kakan här – med samma regler som formulärets skript
	 * använder när det läser kakan direkt: samtycket gäller bara om dess
	 * version stämmer med sajtens samtyckesversion, och okänd version
	 * betyder inget val.
	 *
	 * @return array{statistics:bool,marketing:bool}|null
	 */
	private function read_cookie_consent(): ?array {
		try {
			if ( function_exists( 'rcc_get_consent' ) ) {
				$consent = rcc_get_consent();
				return is_array( $consent ) ? [
					'statistics' => ! empty( $consent['statistics'] ),
					'marketing'  => ! empty( $consent['marketing'] ),
				] : null;
			}

			$name = function_exists( 'rcc_cookie_name' ) ? (string) rcc_cookie_name() : 'relativt_cookie_consent';
			$raw  = isset( $_COOKIE[ $name ] ) && is_string( $_COOKIE[ $name ] ) ? (string) wp_unslash( $_COOKIE[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- JSON som kontrolleras fält för fält nedan.
			if ( '' === $raw || strlen( $raw ) > 4096 || ! function_exists( 'rcc_get_settings' ) ) {
				return null;
			}

			$data = json_decode( $raw, true );
			if ( ! is_array( $data ) ) {
				return null;
			}

			$settings = rcc_get_settings();
			$current  = max( 1, (int) ( is_array( $settings ) ? ( $settings['consent_version'] ?? 1 ) : 1 ) );
			$version  = (int) ( is_scalar( $data['version'] ?? null ) ? $data['version'] : 0 );
			if ( ( $version > 0 ? $version : 1 ) !== $current ) {
				return null;
			}

			$yes = static fn( $value ): bool => true === $value || 'allow' === $value || 'granted' === $value;
			return [
				'statistics' => $yes( $data['statistics'] ?? null ),
				'marketing'  => $yes( $data['marketing'] ?? null ),
			];
		} catch ( \Throwable $e ) {
			// Ett trasigt samtyckesverktyg får aldrig stoppa ett inskick.
			return null;
		}
	}

	/**
	 * Kommer inskicket från sajtens egen domän? En webbläsare skickar
	 * Origin med varje POST; saknas den räknas anropet som sajtens eget.
	 */
	private function same_origin_request(): bool {
		$origin = trim( (string) ( $_SERVER['HTTP_ORIGIN'] ?? '' ) );
		if ( '' === $origin ) {
			return true;
		}

		$host = strtolower( (string) wp_parse_url( $origin, PHP_URL_HOST ) );
		if ( '' === $host ) {
			return false; // Origin: null (sandlådad sida) – kakan följer inte med.
		}

		$own = [ strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) ];
		if ( function_exists( 'site_url' ) ) {
			$own[] = strtolower( (string) wp_parse_url( site_url(), PHP_URL_HOST ) );
		}

		return in_array( $host, $own, true );
	}

	/**
	 * Det sparade cookie-samtycket som etikett => läge, i fast ordning, eller
	 * en tom lista om inskicket inte har något (sparat utan Relativt Cookie
	 * Consent, före 1.18.0 eller från en annan domän).
	 *
	 * @return array<string,string> T.ex. [ 'statistik' => 'Godkänt', 'marknadsföring' => 'Nekat' ].
	 */
	public function cookie_consent_display( int $entry_id ): array {
		$stored = get_post_meta( $entry_id, self::COOKIE_CONSENT_META, true );
		if ( ! is_array( $stored ) ) {
			return [];
		}

		$out = [];
		foreach ( self::COOKIE_CONSENT_CATEGORIES as $category => $label ) {
			$state = (string) ( $stored[ $category ] ?? '' );
			if ( isset( self::COOKIE_CONSENT_STATES[ $state ] ) ) {
				$out[ $label ] = self::COOKIE_CONSENT_STATES[ $state ];
			}
		}
		return $out;
	}

	/**
	 * Besökarens IP. Bakom Cloudflare eller annan proxy är REMOTE_ADDR
	 * proxyns adress – då delar ALLA besökare samma frekvensspärr (fem inskick
	 * per tio minuter för hela sajten) och IP-loggen blir meningslös. Sådana
	 * sajter pekar om via filtret:
	 *
	 *     add_filter( 'relativt_form_client_ip',
	 *         fn( $ip ) => $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $ip );
	 *
	 * Filtrera ALDRIG in X-Forwarded-For rakt av på en sajt utan betrodd
	 * proxy – den headern kan vem som helst skicka, och då väljer spammaren
	 * sin egen frekvensspärr.
	 */
	private function client_ip(): string {
		$ip = (string) apply_filters( 'relativt_form_client_ip', (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}

	/* ---------------------------------------------------------------------
	 * Mail
	 * ------------------------------------------------------------------ */

	private function send_mail( int $form_id, array $values, array $meta ): bool {
		[ $to, $subject ] = $this->resolve_recipient( $form_id, $values );

		if ( '' === $to ) {
			return false;
		}

		$from_email = trim( (string) $this->setting( $form_id, 'xf_from_email', '' ) );
		$from_name  = trim( (string) $this->setting( $form_id, 'xf_from_name', get_bloginfo( 'name' ) ) );

		$headers = [ 'Content-Type: text/html; charset=UTF-8' ];

		if ( is_email( $from_email ) ) {
			$headers[] = sprintf( 'From: %s <%s>', $from_name, $from_email );
		}

		// Svara-till = besökaren, aldrig avsändardomänen.
		$reply = $this->find_reply_to( $values );
		if ( $reply ) {
			$headers[] = 'Reply-To: ' . $reply;
		}

		$recipients = array_filter( array_map( 'trim', explode( ',', $to ) ), 'is_email' );
		if ( ! $recipients ) {
			return false;
		}

		return (bool) wp_mail( $recipients, $subject, $this->mail_body( $form_id, $values, $meta ), $headers );
	}

	/** @return array{0:string,1:string} */
	private function resolve_recipient( int $form_id, array $values ): array {
		// Både tekniskt värde och synlig etikett, så en regel fungerar oavsett
		// vilket av dem kunden skrev in i wp-admin.
		$map = [];
		foreach ( $values as $v ) {
			$map[ $v['key'] ] = [ $v['raw'], $v['value'] ];
		}

		$to      = (string) $this->setting( $form_id, 'xf_to', get_option( 'admin_email' ) );
		$subject = (string) $this->setting( $form_id, 'xf_subject', 'Nytt meddelande från webbplatsen' );

		$rules = function_exists( 'get_field' ) ? get_field( 'xf_rules', $form_id ) : null;
		foreach ( is_array( $rules ) ? $rules : [] as $rule ) {
			$field = sanitize_key( (string) ( $rule['field'] ?? '' ) );
			$email = trim( (string) ( $rule['email'] ?? '' ) );

			if ( '' === $field || '' === $email || ! isset( $map[ $field ] ) ) {
				continue;
			}
			if ( ! $this->matches_any( $map[ $field ], (string) ( $rule['value'] ?? '' ) ) ) {
				continue;
			}

			$to = $email;
			if ( '' !== trim( (string) ( $rule['subject'] ?? '' ) ) ) {
				$subject = (string) $rule['subject'];
			}
			break; // Första matchande regel vinner.
		}

		/*
		 * Ämnet byggs av besökardata ({fältnyckel}) och textrutor behåller
		 * radbrytningar. En rubrik får aldrig innehålla CR/LF – det är så
		 * header-injektion går till. PHPMailer rensar också, men ett
		 * mail-plugin eller en SMTP-krok behöver inte göra det.
		 */
		$subject = trim( (string) preg_replace( '/[\r\n]+/', ' ', $this->interpolate( $subject, $values ) ) );

		return [ $to, $subject ];
	}

	/** Byter {faltnyckel} mot inskickat värde. */
	private function interpolate( string $text, array $values ): string {
		$map = [];
		foreach ( $values as $v ) {
			$map[ '{' . $v['key'] . '}' ] = $v['value'];
		}
		return strtr( $text, $map );
	}

	private function find_reply_to( array $values ): string {
		foreach ( $values as $v ) {
			if ( 'email' === $v['type'] && is_email( $v['value'] ) ) {
				return $v['value'];
			}
		}
		return '';
	}

	private function mail_body( int $form_id, array $values, array $meta ): string {
		$rows = '';
		foreach ( $values as $v ) {
			if ( '' === trim( (string) $v['value'] ) ) {
				continue;
			}
			// URL-fält blir en klickbar länk i mailet i stället för ren text.
			$display = 'url' === $v['type']
				? sprintf(
					'<a href="%1$s" style="color:#11627a;word-break:break-all;">%1$s</a>',
					esc_url( $v['value'] )
				)
				: nl2br( esc_html( $v['value'] ) );
			$rows   .= sprintf(
				'<tr><th align="left" valign="top" style="padding:8px 16px 8px 0;font:600 14px/1.5 Arial,sans-serif;color:#555;white-space:nowrap;">%s</th>'
				. '<td valign="top" style="padding:8px 0;font:400 14px/1.6 Arial,sans-serif;color:#111;">%s</td></tr>',
				esc_html( $v['label'] ),
				$display
			);
		}

		$metarows = '';
		foreach ( $this->meta_labels() as $k => $label ) {
			if ( '' === (string) ( $meta[ $k ] ?? '' ) ) {
				continue;
			}
			$metarows .= sprintf(
				'<tr><th align="left" valign="top" style="padding:4px 16px 4px 0;font:400 12px/1.5 Arial,sans-serif;color:#888;white-space:nowrap;">%s</th>'
				. '<td valign="top" style="padding:4px 0;font:400 12px/1.5 Arial,sans-serif;color:#888;word-break:break-all;">%s</td></tr>',
				esc_html( $label ),
				esc_html( (string) $meta[ $k ] )
			);
		}
		foreach ( $meta['utm'] ?? [] as $k => $v ) {
			if ( in_array( $k, [ 'landing', 'referrer' ], true ) ) {
				continue; // Redovisas redan ovan.
			}
			$metarows .= sprintf(
				'<tr><th align="left" valign="top" style="padding:4px 16px 4px 0;font:400 12px/1.5 Arial,sans-serif;color:#888;">%s</th>'
				. '<td valign="top" style="padding:4px 0;font:400 12px/1.5 Arial,sans-serif;color:#888;">%s</td></tr>',
				esc_html( $this->meta_label( $k ) ),
				esc_html( (string) $v )
			);
		}

		$html = sprintf(
			'<!doctype html><html lang="sv"><body style="margin:0;padding:24px;background:#f6f6f6;">'
			. '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0" style="max-width:640px;margin:0 auto;background:#fff;border-radius:8px;">'
			. '<tr><td style="padding:28px 28px 8px;">'
			. '<p style="margin:0 0 4px;font:600 18px/1.4 Arial,sans-serif;color:#111;">%s</p>'
			. '<p style="margin:0 0 20px;font:400 13px/1.5 Arial,sans-serif;color:#888;">%s</p>'
			. '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0">%s</table>'
			. '</td></tr>'
			. '<tr><td style="padding:8px 28px 28px;border-top:1px solid #eee;">'
			. '<table role="presentation" width="100%%" cellpadding="0" cellspacing="0">%s</table>'
			. '</td></tr></table></body></html>',
			esc_html( get_the_title( $form_id ) ),
			esc_html( get_bloginfo( 'name' ) ),
			$rows,
			$metarows
		);

		/**
		 * Hela mailets HTML (1.9.0). För tillägg som vill visa sina värden
		 * som en tabell i stället för en textrad. Utan lyssnare ändras ingenting.
		 *
		 * @param string $html    Mailets HTML.
		 * @param int    $form_id Formulärets id.
		 * @param array  $values  Värdena i mailet.
		 * @param array  $meta    Metadata.
		 */
		return (string) apply_filters( 'relativt_form_mail_body', $html, $form_id, $values, $meta );
	}

	/* ---------------------------------------------------------------------
	 * Inskick
	 * ------------------------------------------------------------------ */

	private function store_entry( int $form_id, array $values, array $meta ): int {
		$name  = '';
		$email = '';
		foreach ( $values as $v ) {
			if ( '' === $email && 'email' === $v['type'] ) {
				$email = $v['value'];
			}
			if ( '' === $name && 'text' === $v['type'] ) {
				$name = $v['value'];
			}
		}

		$title = trim( $name ) !== '' ? $name : ( $email !== '' ? $email : 'Inskick' );

		// Ingen egen post_date: WordPress stämplar i sajtens tidszon, precis
		// som allt annat innehåll. Fel klockslag = fel tidszon på sajten.
		$entry_id = wp_insert_post( [
			'post_type'   => self::CPT_ENTRY,
			'post_status' => 'publish',
			'post_title'  => wp_strip_all_tags( $title . ' – ' . get_the_title( $form_id ) ),
		], true );

		if ( is_wp_error( $entry_id ) ) {
			return 0;
		}

		update_post_meta( $entry_id, '_xf_form_id', $form_id );
		update_post_meta( $entry_id, '_xf_values', wp_slash( $values ) );
		update_post_meta( $entry_id, '_xf_meta', wp_slash( $meta ) );
		update_post_meta( $entry_id, '_xf_email', $email );

		return (int) $entry_id;
	}

	/* ---------------------------------------------------------------------
	 * Admin
	 * ------------------------------------------------------------------ */

	/**
	 * Byggarens utseende. Ligger inline i den här filen så att installationen
	 * fortfarande bara är en PHP-fil – inga extra filer att ladda upp.
	 */
	public function admin_styles(): void {
		if ( defined( 'RELATIVT_FORM_NO_ADMIN_UI' ) && RELATIVT_FORM_NO_ADMIN_UI ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen || self::CPT_FORM !== ( $screen->post_type ?? '' ) ) {
			return;
		}
		?>
		<style id="relativt-form-admin">
		/* ===== JUSTERA HÄR ===== */
		#xf-fields-wrap { --xf-row-gap: 16px; --xf-border: #c9c9cf; --xf-tint: #f6f7f8; }

		/* Nyckeln är låst och styrs av koden – syns i fältkartan i stället. */
		.acf-field[data-key="field_xf_f_key"] { display: none !important; }

		/* Tydlig avgränsning: varje fält blir ett eget kort med luft omkring. */
		[data-key="field_xf_fields"] .acf-table {
			border: 0 !important;
			border-collapse: separate !important;
			border-spacing: 0 var(--xf-row-gap, 16px) !important;
			background: transparent !important;
		}
		[data-key="field_xf_fields"] .acf-table > tbody > tr.acf-row > td {
			background: #fff;
			border-top: 1px solid var(--xf-border, #c9c9cf) !important;
			border-bottom: 1px solid var(--xf-border, #c9c9cf) !important;
			box-shadow: 0 1px 2px rgba(0, 0, 0, .04);
		}
		[data-key="field_xf_fields"] .acf-table > tbody > tr.acf-row > td:first-child {
			border-left: 1px solid var(--xf-border, #c9c9cf) !important;
			border-radius: 6px 0 0 6px;
			background: var(--xf-tint, #f6f7f8);
			font-weight: 600;
			color: #50575e;
		}
		[data-key="field_xf_fields"] .acf-table > tbody > tr.acf-row > td:last-child {
			border-right: 1px solid var(--xf-border, #c9c9cf) !important;
			border-radius: 0 6px 6px 0;
		}

		/* Ihopfällda rader: kompakta, med etiketten som rubrik. */
		[data-key="field_xf_fields"] .acf-row.-collapsed > td { background: var(--xf-tint, #f6f7f8); }
		[data-key="field_xf_fields"] .acf-row.-collapsed .acf-fields { padding: 4px 0; }

		/* Villkorsraden avvikande, så det syns direkt vilka fält som är styrda. */
		.acf-field[data-key="field_xf_f_cond_field"],
		.acf-field[data-key="field_xf_f_cond_value"] { background: #fbf9f2; }

		/* Fältkartan i sidokolumnen */
		.xf-map { width: 100%; border-collapse: collapse; font-size: 12px; }
		.xf-map th { text-align: left; padding: 4px 8px 4px 0; font-weight: 600; }
		.xf-map td { padding: 4px 8px 4px 0; vertical-align: top; border-top: 1px solid #f0f0f1; }
		.xf-map code { font-size: 11px; padding: 1px 4px; background: #f0f0f1; border-radius: 3px; }
		.xf-map .xf-map-cond { color: #8a8880; }
		.xf-copy { width: 100%; font-family: monospace; padding: 6px; }
		</style>
		<style id="relativt-form-icon-picker">
		<?php echo Relativt_Form_Icons::picker_css( self::ICON_FIELD_KEY ); // phpcs:ignore WordPress.Security.EscapeOutput -- byggs av konstanter i Relativt_Form_Icons, ingen indata. ?>
		<?php echo Relativt_Form_Icons::picker_css( self::NEXT_ICON_FIELD_KEY ); // phpcs:ignore WordPress.Security.EscapeOutput -- som ovan. ?>
		<?php echo Relativt_Form_Icons::picker_css( self::PREV_ICON_FIELD_KEY ); // phpcs:ignore WordPress.Security.EscapeOutput -- som ovan. ?>
		</style>
		<script>
		// Ger repeatern ett id som CSS-variablerna ovan kan hänga på.
		document.addEventListener('DOMContentLoaded', () => {
			document.querySelector('[data-key="field_xf_fields"]')?.setAttribute('id', 'xf-fields-wrap');
		});
		</script>
		<?php
	}

	/**
	 * Varnar i formulär- och inskicksvyerna när mail inte kunnat skickas.
	 *
	 * Kolumnen "Misslyckades" fanns redan i 1.0, men ingen tittar i en lista
	 * man inte vet att man borde öppna. Ett trasigt SMTP ska synas samma dag,
	 * inte upptäckas veckan efter när kunden undrar var alla leads tog vägen.
	 */
	public function mail_failure_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'edit_pages' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'edit' !== ( $screen->base ?? '' )
			|| ! in_array( $screen->post_type ?? '', [ self::CPT_FORM, self::CPT_ENTRY ], true ) ) {
			return;
		}

		$failed = new WP_Query( [
			'post_type'      => self::CPT_ENTRY,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_key'       => '_xf_mail_ok',
			'meta_value'     => '0',
			'no_found_rows'  => false,
		] );

		$count = (int) $failed->found_posts;
		if ( $count < 1 ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p><strong>Relativt Formulär:</strong> %s <a href="%s">Visa %s</a> – inskicken finns sparade, men mottagaren har inte fått något mail. Kontrollera SMTP-inställningarna.</p></div>',
			esc_html( 1 === $count ? 'Ett inskick har ett mail som inte kunde skickas.' : sprintf( '%d inskick har mail som inte kunde skickas.', $count ) ),
			esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&xf_mail=failed' ) ),
			esc_html( 1 === $count ? 'inskicket' : 'inskicken' )
		);
	}

	/**
	 * Två lägen som annars vore tysta:
	 *  - på formuläret: Kräv Turnstile är på men en nyckel saknas, så
	 *    formuläret skickas utan Turnstile;
	 *  - i formulär- och inskicksvyerna: Cloudflare gick inte att nå, eller
	 *    avvisade secret. Samma mönster som mail_failure_notice().
	 */
	public function turnstile_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'edit_pages' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->post_type ?? '', [ self::CPT_FORM, self::CPT_ENTRY ], true ) ) {
			return;
		}

		if ( 'post' === ( $screen->base ?? '' ) && self::CPT_FORM === ( $screen->post_type ?? '' ) ) {
			$form_id = $this->current_admin_post_id();
			$state   = $form_id ? $this->turnstile_state( $form_id ) : null;
			if ( $state && 'missing' === $state['state'] ) {
				printf(
					'<div class="notice notice-warning"><p><strong>Relativt Formulär:</strong> Kräv Turnstile är påslaget, men %s saknas. Formuläret skickas utan Turnstile tills nycklarna finns under <a href="%s">Formulär → Standardvärden</a> eller i wp-config.php.</p></div>',
					esc_html( implode( ' och ', $state['missing'] ) ),
					esc_url( admin_url( 'edit.php?post_type=' . self::CPT_FORM . '&page=relativt-form-defaults' ) )
				);
			}
		}

		$issue = get_transient( self::TURNSTILE_ISSUE );
		if ( ! is_array( $issue ) ) {
			return;
		}

		$when = function_exists( 'wp_date' ) ? wp_date( 'Y-m-d H:i', (int) ( $issue['time'] ?? 0 ) ) : gmdate( 'Y-m-d H:i', (int) ( $issue['time'] ?? 0 ) );

		printf(
			'<div class="notice notice-error"><p><strong>Relativt Formulär:</strong> %s (senast %s)</p></div>',
			esc_html( 'secret' === ( $issue['kind'] ?? '' )
				? 'Cloudflare avvisar Turnstile-secret, så alla inskick från formulär med Turnstile stoppas. Kontrollera nyckeln under Formulär → Standardvärden eller i wp-config.php.'
				: 'Cloudflare Turnstile gick inte att nå. Inskicken släpps igenom utan Turnstile-kontroll tills verifieringen fungerar igen. Kontrollera att servern når challenges.cloudflare.com.' ),
			esc_html( $when )
		);
	}

	/**
	 * Flerstegsformulär (1.14.0) på formulärets redigeringsskärm. Tre lägen
	 * som annars bara syns på sajten:
	 *  - reglaget är på men fältlistan ger färre än två steg, så formuläret
	 *    visas som ett vanligt formulär;
	 *  - fältlistan har stegrader men reglaget är av, så raderna blir rubriker;
	 *  - ett steg styrs av ett fält som besökaren inte hunnit svara på när
	 *    steget ska visas (fältet ligger i samma eller ett senare steg).
	 */
	public function multistep_notice(): void {
		if ( ! function_exists( 'get_current_screen' ) || ! current_user_can( 'edit_pages' ) ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || 'post' !== ( $screen->base ?? '' ) || self::CPT_FORM !== ( $screen->post_type ?? '' ) ) {
			return;
		}

		$form_id = $this->current_admin_post_id();
		if ( ! $form_id ) {
			return;
		}

		foreach ( $this->multistep_issues( $form_id ) as $issue ) {
			printf(
				'<div class="notice notice-%s"><p><strong>Relativt Formulär:</strong> %s</p></div>',
				esc_attr( $issue['level'] ),
				esc_html( $issue['text'] )
			);
		}
	}

	/**
	 * Det multistep_notice() visar, skilt från utskriften så att det går att testa.
	 *
	 * @return array<int,array{level:string,text:string}>
	 */
	public function multistep_issues( int $form_id ): array {
		$fields  = $this->get_fields( $form_id );
		$on      = (bool) $this->setting( $form_id, 'xf_multistep' );
		$has_row = in_array( 'step', array_column( $fields, 'type' ), true );
		$issues  = [];

		if ( $on && ! $this->is_multistep( $form_id, $fields ) ) {
			$issues[] = [
				'level' => 'warning',
				'text'  => 'Flerstegsformulär är påslaget, men fältlistan ger inte två steg. Formuläret visas som ett vanligt formulär tills det finns fält både före och efter en rad av typen "Nytt steg".',
			];
		}

		if ( ! $on && $has_row ) {
			$issues[] = [
				'level' => 'info',
				'text'  => 'Fältlistan har rader av typen "Nytt steg", men Flerstegsformulär är avstängt under Inställningar → Steg. Raderna visas som rubriker.',
			];
		}

		if ( $on && $this->is_multistep( $form_id, $fields ) ) {
			$step_of = [];
			foreach ( $this->split_steps( $form_id, $fields ) as $i => $step ) {
				foreach ( $step['fields'] as $f ) {
					if ( '' !== $f['key'] ) {
						$step_of[ $f['key'] ] = $i;
					}
				}
			}
			foreach ( $this->split_steps( $form_id, $fields ) as $i => $step ) {
				if ( '' !== $step['cond_field'] && ( $step_of[ $step['cond_field'] ] ?? -1 ) >= $i ) {
					$issues[] = [
						'level' => 'warning',
						'text'  => sprintf(
							'Steg %d%s styrs av fältet "%s", som ligger i samma eller ett senare steg. Villkoret för ett steg måste bero på ett fält i ett tidigare steg – annars har besökaren inte hunnit svara när steget ska visas.',
							$i + 1,
							'' !== $step['title'] ? ' ("' . $step['title'] . '")' : '',
							$step['cond_field']
						),
					];
				}
			}
		}

		return $issues;
	}

	public function add_meta_boxes(): void {
		add_meta_box(
			'xf_shortcode',
			'Shortcode',
			[ $this, 'render_shortcode_box' ],
			self::CPT_FORM,
			'side',
			'high'
		);

		add_meta_box(
			'xf_map',
			'Fältkarta',
			[ $this, 'render_map_box' ],
			self::CPT_FORM,
			'side',
			'default'
		);

		add_meta_box(
			'xf_entry',
			'Inskick',
			[ $this, 'render_entry_box' ],
			self::CPT_ENTRY,
			'normal',
			'high'
		);
	}

	public function render_shortcode_box( $post ): void {
		$fields = $this->get_fields( $post->ID );
		$choice = null;
		foreach ( $fields as $f ) {
			if ( in_array( $f['type'], [ 'buttons', 'radio', 'select' ], true ) && $f['choices'] ) {
				$choice = $f;
				break;
			}
		}

		echo '<p style="margin-top:0">Klistra in shortcoden där formuläret ska visas:</p>';
		printf(
			'<input type="text" readonly value="[relativt_formular id=&quot;%d&quot;]" onclick="this.select()" class="xf-copy">',
			$post->ID
		);

		if ( $choice ) {
			$first = array_key_first( $choice['choices'] );
			echo '<p style="margin-bottom:4px">Med förvalt värde:</p>';
			printf(
				'<input type="text" readonly value="[relativt_formular id=&quot;%d&quot; %s=&quot;%s&quot;]" onclick="this.select()" class="xf-copy">',
				$post->ID,
				esc_attr( $choice['key'] ),
				esc_attr( (string) $first )
			);
			printf(
				'<p class="description">Vilken fältnyckel som helst fungerar som attribut. Samma sak via URL: <code>?%s=%s</code></p>',
				esc_html( $choice['key'] ),
				esc_html( (string) $first )
			);
		}
	}

	/**
	 * Överblick över formuläret: alla fält, deras nycklar och villkor på ett
	 * ställe. Ersätter Nyckel-rutan som togs bort ur byggaren, och gör det
	 * möjligt att se hela formulärets struktur utan att fälla ut varje rad.
	 */
	public function render_map_box( $post ): void {
		/*
		 * Hela kartan är en bekvämlighet. Går något fel här ska det ALDRIG
		 * kunna ta ned redigeringsvyn – då står kunden utan formulärbyggare
		 * för en sidokolumns skull.
		 */
		try {
			$this->print_map( (int) ( is_object( $post ) ? $post->ID : $post ) );
		} catch ( Throwable $e ) {
			printf(
				'<p class="description">Fältkartan kunde inte visas: %s</p>',
				esc_html( $e->getMessage() )
			);
		}
	}

	private function print_map( int $form_id ): void {
		$fields = $this->get_fields( $form_id );

		if ( ! $fields ) {
			echo '<p class="description">Lägg till fält så visas de här.</p>';
			return;
		}

		$types  = self::field_type_labels();
		$labels = [];
		foreach ( $fields as $f ) {
			$labels[ $f['key'] ] = $f['label'];
		}

		echo '<table class="xf-map"><tbody>';
		foreach ( $fields as $f ) {
			$cond = '';
			if ( 'confirm' === $f['type'] ) {
				$cond .= '' !== $f['confirm_type']
					? sprintf( '<div class="xf-map-cond">bekräftar %s, sparas inte</div>', esc_html( $labels[ $f['confirm'] ] ?? $f['confirm'] ) )
					: '<div class="xf-map-cond" style="color:#b32d2e">saknar fält att stämma med – visas inte</div>';
			}
			if ( '' !== $f['cond_field'] ) {
				$cond .= sprintf(
					'<div class="xf-map-cond">visas om %s = %s</div>',
					esc_html( $labels[ $f['cond_field'] ] ?? $f['cond_field'] ),
					esc_html( '' !== $f['cond_value'] ? $f['cond_value'] : 'ifyllt' )
				);
			}

			printf(
				'<tr><td><strong>%s</strong>%s%s<br><code>%s</code></td><td>%s%s</td></tr>',
				esc_html( '' !== $f['label'] ? $f['label'] : '(utan etikett)' ),
				$f['required'] ? ' <span style="color:#b32d2e" title="Obligatoriskt">*</span>' : '',
				$cond, // phpcs:ignore
				esc_html( $f['key'] ),
				esc_html( $types[ $f['type'] ] ?? $f['type'] ),
				$f['stats'] ? '<br><span class="xf-map-stats" style="color:#646970;font-size:11px">i statistiken</span>' : ''
			);
		}
		echo '</tbody></table>';

		echo '<p class="description" style="margin-top:10px">Nyckeln i grått används i mottagarreglerna, i villkoren och som attribut i shortcoden. Den är låst och ändras aldrig, även om du byter etikett.</p>';
	}

	public function render_entry_box( $post ): void {
		$values = get_post_meta( $post->ID, '_xf_values', true );
		$meta   = get_post_meta( $post->ID, '_xf_meta', true );
		$ok     = get_post_meta( $post->ID, '_xf_mail_ok', true );

		if ( '0' === $ok ) {
			echo '<div class="notice notice-error inline"><p><strong>Mailet kunde inte skickas.</strong> Kontrollera SMTP-inställningarna.</p></div>';
		}

		echo '<table class="widefat striped"><tbody>';
		foreach ( is_array( $values ) ? $values : [] as $v ) {
			printf(
				'<tr><th style="width:200px">%s</th><td>%s</td></tr>',
				esc_html( (string) ( $v['label'] ?? '' ) ),
				nl2br( esc_html( (string) ( $v['value'] ?? '' ) ) )
			);
		}
		echo '</tbody></table>';

		if ( is_array( $meta ) ) {
			echo '<h4>Metadata</h4><table class="widefat striped"><tbody>';

			// Fast ordning enligt etikettlistan, så vyn ser likadan ut varje gång.
			foreach ( $this->meta_labels() as $k => $label ) {
				if ( '' === (string) ( $meta[ $k ] ?? '' ) ) {
					continue;
				}
				printf(
					'<tr><th style="width:200px">%s</th><td>%s</td></tr>',
					esc_html( $label ),
					esc_html( (string) $meta[ $k ] )
				);
			}

			$utm = array_diff_key( $meta['utm'] ?? [], [ 'landing' => 1, 'referrer' => 1 ] );
			if ( $utm ) {
				echo '<tr><th colspan="2" style="padding-top:12px">Kampanj</th></tr>';
				foreach ( $utm as $k => $v ) {
					printf(
						'<tr><th style="width:200px">%s</th><td>%s</td></tr>',
						esc_html( $this->meta_label( $k ) ),
						esc_html( (string) $v )
					);
				}
			}

			echo '</tbody></table>';
		}

		// 1.18.0: cookie-samtycket, bara för inskick som har det.
		$cookie_consent = $this->cookie_consent_display( (int) $post->ID );
		if ( $cookie_consent ) {
			echo '<h4>Cookie-samtycke</h4><table class="widefat striped"><tbody>';
			foreach ( $cookie_consent as $label => $state ) {
				printf(
					'<tr><th style="width:200px">%s</th><td>%s</td></tr>',
					esc_html( ucfirst( $label ) ),
					esc_html( $state )
				);
			}
			echo '</tbody></table>';
			echo '<p class="description">Besökarens val i cookie-rutan när formuläret skickades.</p>';
		}

		// 1.17.0: webhookens status och Skicka om, bara för inskick som har en webhook.
		if ( class_exists( 'Relativt_Form_Webhook', false ) ) {
			echo Relativt_Form_Webhook::instance()->entry_box( (int) $post->ID ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapad i metoden.
		}
	}

	public function form_columns( array $cols ): array {
		$new = [];
		foreach ( $cols as $k => $v ) {
			$new[ $k ] = $v;
			if ( 'title' === $k ) {
				$new['xf_shortcode'] = 'Shortcode';
				$new['xf_count']     = 'Inskick';
			}
		}
		return $new;
	}

	public function form_column( string $col, int $post_id ): void {
		if ( 'xf_shortcode' === $col ) {
			printf( '<code>[relativt_formular id="%d"]</code>', $post_id );
		}
		if ( 'xf_count' === $col ) {
			$q = new WP_Query( [
				'post_type'      => self::CPT_ENTRY,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_xf_form_id',
				'meta_value'     => $post_id,
				'no_found_rows'  => false,
			] );
			printf(
				'<a href="%s">%d</a>',
				esc_url( admin_url( 'edit.php?post_type=' . self::CPT_ENTRY . '&xf_form=' . $post_id ) ),
				(int) $q->found_posts
			);
		}
	}

	public function entry_columns( array $cols ): array {
		return [
			'cb'        => $cols['cb'] ?? '',
			'title'     => 'Inskick',
			'xf_form'   => 'Formulär',
			'xf_email'  => 'E-post',
			'xf_source' => 'Källa',
			'xf_mail'   => 'Mail',
			'date'      => 'Datum',
		];
	}

	public function entry_column( string $col, int $post_id ): void {
		switch ( $col ) {
			case 'xf_form':
				$fid = (int) get_post_meta( $post_id, '_xf_form_id', true );
				echo esc_html( $fid ? (string) get_the_title( $fid ) : '—' );
				break;

			case 'xf_email':
				$email = (string) get_post_meta( $post_id, '_xf_email', true );
				echo $email ? '<a href="mailto:' . esc_attr( $email ) . '">' . esc_html( $email ) . '</a>' : '—';
				break;

			case 'xf_source':
				$meta = get_post_meta( $post_id, '_xf_meta', true );
				$utm  = is_array( $meta ) ? ( $meta['utm'] ?? [] ) : [];
				if ( $utm ) {
					echo esc_html( implode( ' / ', array_filter( [ $utm['utm_source'] ?? '', $utm['utm_medium'] ?? '', $utm['utm_campaign'] ?? '' ] ) ) );
				} else {
					$ref = is_array( $meta ) ? ( $meta['referrer'] ?? '' ) : '';
					echo $ref ? esc_html( (string) wp_parse_url( $ref, PHP_URL_HOST ) ) : 'Direkt';
				}
				break;

			case 'xf_mail':
				echo '0' === get_post_meta( $post_id, '_xf_mail_ok', true )
					? '<span style="color:#b32d2e">Misslyckades</span>'
					: '<span style="color:#008a20">Skickat</span>';
				// 1.17.0: webhookens status, bara för inskick som har en.
				if ( class_exists( 'Relativt_Form_Webhook', false ) ) {
					echo Relativt_Form_Webhook::instance()->list_label( $post_id ); // phpcs:ignore WordPress.Security.EscapeOutput -- escapad i metoden.
				}
				break;
		}
	}

	public function entry_filter_dropdown(): void {
		global $typenow;
		if ( self::CPT_ENTRY !== $typenow ) {
			return;
		}

		$forms   = get_posts( [ 'post_type' => self::CPT_FORM, 'numberposts' => -1, 'orderby' => 'title', 'order' => 'ASC' ] );
		$current = (int) ( $_GET['xf_form'] ?? 0 );

		echo '<select name="xf_form"><option value="">Alla formulär</option>';
		foreach ( $forms as $form ) {
			printf(
				'<option value="%d"%s>%s</option>',
				$form->ID,
				selected( $current, $form->ID, false ),
				esc_html( $form->post_title )
			);
		}
		echo '</select>';

		printf(
			' <a class="button" href="%s">Exportera CSV</a>',
			esc_url( wp_nonce_url(
				admin_url( 'admin-post.php?action=relativt_form_export&xf_form=' . $current ),
				'relativt_form_export'
			) )
		);
	}

	public function export_csv(): void {
		if ( ! current_user_can( 'edit_pages' ) || ! wp_verify_nonce( (string) ( $_GET['_wpnonce'] ?? '' ), 'relativt_form_export' ) ) {
			wp_die( 'Åtkomst nekad.' );
		}

		$form_id = (int) ( $_GET['xf_form'] ?? 0 );
		$args    = [
			'post_type'      => self::CPT_ENTRY,
			'posts_per_page' => -1,
			'orderby'        => 'date',
			'order'          => 'DESC',
		];
		if ( $form_id ) {
			$args['meta_key']   = '_xf_form_id';
			$args['meta_value'] = $form_id;
		}

		$entries = get_posts( $args );
		$columns = [ 'Datum', 'Formulär' ];
		$rows    = [];

		/*
		 * 1.16.0: sidtitel och post-ID ur inskick med sidkontext. De hålls
		 * under egna nycklar – ett formulär kan ha ett fält som heter
		 * "Sidtitel" – och läggs sist, efter alla befintliga kolumner, och
		 * bara om något av inskicken har dem. Exporten är annars oförändrad.
		 */
		$tail      = [ "\0post_title" => 'Sidtitel', "\0post_id" => 'Post-ID' ];
		$tail_used = false;

		/*
		 * 1.18.0: cookie-samtycket, allra sist och bara om något av inskicken
		 * har det. Inskick utan (äldre, eller från en annan domän) får tomma
		 * celler – skilt från "Inget val".
		 */
		$cookie_tail = [];
		foreach ( self::COOKIE_CONSENT_CATEGORIES as $label ) {
			$cookie_tail[ "\0cookie_" . $label ] = 'Cookie-samtycke ' . $label;
		}
		$cookie_used = false;

		foreach ( $entries as $entry ) {
			$values = get_post_meta( $entry->ID, '_xf_values', true );
			$meta   = get_post_meta( $entry->ID, '_xf_meta', true );
			$fid    = (int) get_post_meta( $entry->ID, '_xf_form_id', true );

			$row = [ 'Datum' => get_the_date( 'Y-m-d H:i', $entry ), 'Formulär' => (string) get_the_title( $fid ) ];

			foreach ( is_array( $values ) ? $values : [] as $v ) {
				$label = (string) ( $v['label'] ?? '' );
				$row[ $label ] = (string) ( $v['value'] ?? '' );
				if ( ! in_array( $label, $columns, true ) ) {
					$columns[] = $label;
				}
			}
			if ( is_array( $meta ) && '' !== (string) ( $meta['consent'] ?? '' ) ) {
				$row['Samtycke'] = (string) $meta['consent'];
				if ( ! in_array( 'Samtycke', $columns, true ) ) {
					$columns[] = 'Samtycke';
				}
			}
			foreach ( is_array( $meta ) ? ( $meta['utm'] ?? [] ) : [] as $k => $v ) {
				$label         = $this->meta_label( $k );
				$row[ $label ] = (string) $v;
				if ( ! in_array( $label, $columns, true ) ) {
					$columns[] = $label;
				}
			}
			if ( is_array( $meta ) && ! empty( $meta['post_id'] ) ) {
				$row["\0post_title"] = (string) ( $meta['post_title'] ?? '' );
				$row["\0post_id"]    = (string) $meta['post_id'];
				$tail_used           = true;
			}
			foreach ( $this->cookie_consent_display( (int) $entry->ID ) as $label => $state ) {
				$row[ "\0cookie_" . $label ] = $state;
				$cookie_used                  = true;
			}

			$rows[] = $row;
		}

		$header = $columns;
		if ( $tail_used ) {
			$columns = array_merge( $columns, array_keys( $tail ) );
			$header  = array_merge( $header, array_values( $tail ) );
		}
		if ( $cookie_used ) {
			$columns = array_merge( $columns, array_keys( $cookie_tail ) );
			$header  = array_merge( $header, array_values( $cookie_tail ) );
		}

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=inskick-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fprintf( $out, chr( 0xEF ) . chr( 0xBB ) . chr( 0xBF ) ); // BOM så Excel läser å ä ö.
		fputcsv( $out, array_map( [ self::class, 'csv_guard' ], $header ), ';' );
		foreach ( $rows as $row ) {
			fputcsv( $out, array_map( fn( $c ) => self::csv_guard( (string) ( $row[ $c ] ?? '' ) ), $columns ), ';' );
		}
		fclose( $out );
		exit;
	}

	/**
	 * Skydd mot formelinjektion i kalkylprogram. Ett inskick som börjar med
	 * = + - eller @ tolkas som FORMEL när kunden öppnar CSV:n i Excel –
	 * =HYPERLINK() och värre. Cellen är besökardata och ska aldrig exekveras;
	 * den inledande apostrofen tvingar Excel att läsa den som text.
	 */
	private static function csv_guard( string $value ): string {
		return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
	}

	/* ---------------------------------------------------------------------
	 * Gallring
	 * ------------------------------------------------------------------ */

	public function schedule_cleanup(): void {
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	public function run_cleanup(): void {
		$forms = get_posts( [ 'post_type' => self::CPT_FORM, 'numberposts' => -1, 'fields' => 'ids' ] );

		foreach ( $forms as $form_id ) {
			$days = $this->retention_days( (int) $form_id );
			if ( $days < 1 ) {
				continue;
			}

			/*
			 * Batchvis tills det är tomt, med ett tak. Ett fast tak på 200 per
			 * dygn lät en stor backlog – t.ex. gallring som slås på för ett
			 * formulär med tusentals gamla inskick – ta veckor att beta av.
			 * Taket finns kvar som skyddsnät mot en skenande cron-körning.
			 */
			for ( $batch = 0; $batch < 25; $batch++ ) {
				$old = get_posts( [
					'post_type'      => self::CPT_ENTRY,
					'posts_per_page' => 200,
					'fields'         => 'ids',
					'meta_key'       => '_xf_form_id',
					'meta_value'     => $form_id,
					'date_query'     => [ [ 'before' => $days . ' days ago' ] ],
				] );

				foreach ( $old as $entry_id ) {
					wp_delete_post( $entry_id, true );
				}

				if ( count( $old ) < 200 ) {
					break;
				}
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Integritetsverktygen (1.8.0)
	 *
	 * Verktyg → Exportera personuppgifter / Radera personuppgifter. Inskicken
	 * hittas på e-postadressen: alla fält av typen E-post räknas, inte bara
	 * det första. WordPress anropar i omgångar tills done är sant.
	 * ------------------------------------------------------------------ */

	public function register_privacy_exporter( $exporters ) {
		$exporters = is_array( $exporters ) ? $exporters : [];
		$exporters['relativt-formular'] = [
			'exporter_friendly_name' => 'Formulärinskick (Relativt Formulär)',
			'callback'               => [ $this, 'privacy_export' ],
		];
		return $exporters;
	}

	public function register_privacy_eraser( $erasers ) {
		$erasers = is_array( $erasers ) ? $erasers : [];
		$erasers['relativt-formular'] = [
			'eraser_friendly_name' => 'Formulärinskick (Relativt Formulär)',
			'callback'             => [ $this, 'privacy_erase' ],
		];
		return $erasers;
	}

	/**
	 * Inskick med adressen, en omgång i taget.
	 *
	 * Frågan är bred (adressen någonstans i fältvärdena) och smalnas av i PHP,
	 * så att en adress som bara nämns i ett meddelande inte räknas.
	 *
	 * @return array{0:int,1:list<int>} [antal träffar i frågan, inskick som verkligen har adressen]
	 */
	private function entries_for_email( string $email, int $page ): array {
		$email = strtolower( trim( $email ) );
		if ( '' === $email || ! str_contains( $email, '@' ) ) {
			return [ 0, [] ];
		}

		$found = get_posts( [
			'post_type'        => self::CPT_ENTRY,
			'post_status'      => 'any',
			'posts_per_page'   => self::PRIVACY_BATCH,
			'paged'            => max( 1, $page ),
			'orderby'          => 'ID',
			'order'            => 'ASC',
			'fields'           => 'ids',
			'no_found_rows'    => true,
			'meta_query'       => [
				'relation' => 'OR',
				[ 'key' => '_xf_email', 'value' => $email ],
				[ 'key' => '_xf_values', 'value' => '"' . $email . '"', 'compare' => 'LIKE' ],
			],
		] );
		$found = is_array( $found ) ? array_map( 'intval', $found ) : [];

		$ids = array_values( array_filter( $found, fn( int $id ) => $this->entry_has_email( $id, $email ) ) );

		return [ count( $found ), $ids ];
	}

	private function entry_has_email( int $entry_id, string $email ): bool {
		if ( strtolower( trim( (string) get_post_meta( $entry_id, '_xf_email', true ) ) ) === $email ) {
			return true;
		}
		$values = get_post_meta( $entry_id, '_xf_values', true );
		foreach ( is_array( $values ) ? $values : [] as $v ) {
			if ( 'email' === ( $v['type'] ?? '' ) && strtolower( trim( (string) ( $v['value'] ?? '' ) ) ) === $email ) {
				return true;
			}
		}
		return false;
	}

	public function privacy_export( $email, $page = 1 ): array {
		[ $found, $ids ] = $this->entries_for_email( (string) $email, (int) $page );

		$items = [];
		foreach ( $ids as $id ) {
			$items[] = [
				'group_id'          => 'relativt-formular',
				'group_label'       => 'Formulärinskick',
				'group_description' => 'Det du skickat via formulären på webbplatsen, med uppgifterna som sparades tillsammans med inskicket.',
				'item_id'           => 'xf-entry-' . $id,
				'data'              => $this->privacy_data( $id ),
			];
		}

		return [ 'data' => $items, 'done' => $found < self::PRIVACY_BATCH ];
	}

	/** @return list<array{name:string,value:string}> */
	private function privacy_data( int $entry_id ): array {
		$form_id = (int) get_post_meta( $entry_id, '_xf_form_id', true );
		$data    = [
			[ 'name' => 'Formulär', 'value' => (string) get_the_title( $form_id ) ],
			[ 'name' => 'Inskickat', 'value' => (string) get_the_date( 'Y-m-d H:i', $entry_id ) ],
		];

		$values = get_post_meta( $entry_id, '_xf_values', true );
		foreach ( is_array( $values ) ? $values : [] as $v ) {
			$value = (string) ( $v['value'] ?? '' );
			if ( '' !== trim( $value ) ) {
				$data[] = [ 'name' => (string) ( $v['label'] ?? '' ), 'value' => $value ];
			}
		}

		$meta = get_post_meta( $entry_id, '_xf_meta', true );
		$meta = is_array( $meta ) ? $meta : [];
		foreach ( $this->meta_labels() as $k => $label ) {
			if ( in_array( $k, [ 'date', 'time' ], true ) || '' === (string) ( $meta[ $k ] ?? '' ) ) {
				continue; // Datum och tid står redan i Inskickat.
			}
			$data[] = [ 'name' => $label, 'value' => (string) $meta[ $k ] ];
		}
		foreach ( is_array( $meta['utm'] ?? null ) ? $meta['utm'] : [] as $k => $v ) {
			$data[] = [ 'name' => $this->meta_label( (string) $k ), 'value' => (string) $v ];
		}
		// 1.18.0: bara för inskick som har cookie-samtycket.
		foreach ( $this->cookie_consent_display( $entry_id ) as $label => $state ) {
			$data[] = [ 'name' => 'Cookie-samtycke ' . $label, 'value' => $state ];
		}

		return $data;
	}

	/**
	 * Raderar inskicken helt – ett inskick är besökarens eget meddelande, så
	 * det finns inget meningsfullt att anonymisera och spara.
	 *
	 * Inskick som måste sparas (t.ex. bokföringskrav) behålls med filtret
	 * relativt_form_privacy_erase, och redovisas då som kvarhållna.
	 *
	 * Frågar alltid omgång 1: raderade inskick försvinner ur nästa fråga.
	 * Klar när omgången inte var full, eller när inget kunde raderas – annars
	 * skulle kvarhållna inskick hålla verktyget kvar i en evig loop.
	 */
	public function privacy_erase( $email, $page = 1 ): array {
		[ $found, $ids ] = $this->entries_for_email( (string) $email, 1 );

		$removed  = 0;
		$retained = 0;
		foreach ( $ids as $id ) {
			if ( ! apply_filters( 'relativt_form_privacy_erase', true, $id ) ) {
				$retained++;
				continue;
			}
			if ( wp_delete_post( $id, true ) ) {
				$removed++;
			} else {
				$retained++;
			}
		}

		return [
			'items_removed'  => $removed > 0,
			'items_retained' => $retained > 0,
			'messages'       => $retained > 0
				? [ sprintf( '%d formulärinskick behölls och raderades inte.', $retained ) ]
				: [],
			'done'           => $found < self::PRIVACY_BATCH || 0 === $removed,
		];
	}

	/* ---------------------------------------------------------------------
	 * Hjälpare
	 * ------------------------------------------------------------------ */

	/**
	 * Tillåtna taggar för knappikonen. wp_kses_post() släpper inte igenom
	 * <svg>, så filtret relativt_form_submit_icon behöver en egen lista.
	 */
	private static function svg_kses(): array {
		return [
			'svg'  => [ 'xmlns' => true, 'viewbox' => true, 'width' => true, 'height' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'aria-hidden' => true, 'focusable' => true, 'class' => true ],
			'path' => [ 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ],
			'g'    => [ 'fill' => true, 'stroke' => true, 'transform' => true ],
			'circle' => [ 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ],
			'rect' => [ 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'fill' => true, 'stroke' => true ],
			'line' => [ 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true ],
			'polyline' => [ 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true ],
			'polygon'  => [ 'points' => true, 'fill' => true, 'stroke' => true ],
			'title'    => [],
		];
	}

	private function slugify( string $text ): string {
		$map  = [ 'å' => 'a', 'ä' => 'a', 'ö' => 'o', 'Å' => 'a', 'Ä' => 'a', 'Ö' => 'o', 'é' => 'e', 'è' => 'e', 'ü' => 'u' ];
		$text = strtr( mb_strtolower( trim( $text ) ), $map );
		$text = preg_replace( '/[^a-z0-9]+/', '_', $text ) ?? '';
		return trim( $text, '_' );
	}
}

endif; // class_exists-vakten överst.
