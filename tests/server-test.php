<?php
/**
 * Servertester för class-relativt-form.php – validering, villkor, routing, mail.
 * Körs: php tests/server-test.php
 *
 * Ingen testram, bara assert-funktioner. Poängen är att fånga de fel som
 * faktiskt kan uppstå: att ett dolt fält kräver ifyllnad, att en regel inte
 * träffar för att kunden skrev etiketten, att ett förfalskat värde släpps in.
 */

require __DIR__ . '/harness.php';

$engine = Relativt_Form::instance();
$ref    = new ReflectionClass( $engine );

/** Kör en privat/skyddad metod. */
function call( object $object, string $method, array $args = [] ) {
	$m = ( new ReflectionClass( $object ) )->getMethod( $method );
	xf_accessible( $m );
	return $m->invokeArgs( $object, $args );
}

$passed = 0;
$failed = 0;

function check( string $name, bool $condition, string $detail = '' ): void {
	global $passed, $failed;
	if ( $condition ) {
		$passed++;
		echo "  ok   {$name}\n";
	} else {
		$failed++;
		echo "  FEL  {$name}" . ( $detail ? " – {$detail}" : '' ) . "\n";
	}
}

function value_of( array $values, string $key ): ?string {
	foreach ( $values as $v ) {
		if ( $v['key'] === $key ) {
			return $v['value'];
		}
	}
	return null;
}

echo "\nUppstart\n";

/*
 * Regression 2026-08-12. Vakten mot dubbel inläsning låg som
 * `if (class_exists(...)) return;` FÖRE klassdeklarationen. PHP tidigbinder
 * klasser på toppnivå redan vid kompilering, så vakten såg alltid sin egen
 * klass och filen returnerade innan uppstarten. Resultat: klassen fanns i
 * minnet, men inte en enda hook registrerades och posttyperna dök aldrig upp
 * i wp-admin. De här tre testerna hade fångat det direkt.
 */
check( 'klassen deklareras', class_exists( 'Relativt_Form', false ) );
check( 'motorn STARTAS när filen laddas', hooked_methods( 'init' ) !== [], 'inga init-hookar – uppstarten nåddes aldrig' );
check( 'posttyperna hängs på init', in_array( 'register_post_types', hooked_methods( 'init' ), true ) );
check( 'shortcoden hängs på init', in_array( 'register_shortcode', hooked_methods( 'init' ), true ) );
check( 'fältgrupperna hängs på acf/init', in_array( 'register_fields', hooked_methods( 'acf/init' ), true ) );
check( 'REST-rutterna hängs på rest_api_init', in_array( 'register_routes', hooked_methods( 'rest_api_init' ), true ) );

// Dubbel inläsning ska inte krascha – vakten måste fortfarande fungera.
$before = count( $GLOBALS['__hooks'] );
require __DIR__ . '/../relativt-formular.php';
check( 'filen tål att laddas två gånger', true );
check( 'andra inläsningen dubblerar inga hookar', count( $GLOBALS['__hooks'] ) === $before );

$engine->register_post_types();
$types = $GLOBALS['__post_types'];
check( 'posttypen relativt_form registreras', isset( $types['relativt_form'] ) );
check( 'posttypen relativt_entry registreras', isset( $types['relativt_entry'] ) );
check( 'map_meta_cap är på (annars nekas admin att öppna formulär)', ! empty( $types['relativt_form']['map_meta_cap'] ) );
check( 'inskick kan inte skapas för hand', ( $types['relativt_entry']['capabilities']['create_posts'] ?? '' ) === 'do_not_allow' );

echo "\nFormulärbyggaren i wp-admin\n";

$engine->register_fields();
$builder = $GLOBALS['__field_groups']['group_xf_fields']['fields'][0] ?? [];

check( 'fältbyggaren registreras', ( $builder['type'] ?? '' ) === 'repeater' );
check( 'raderna fälls ihop till sin etikett', ( $builder['collapsed'] ?? '' ) === 'field_xf_f_label' );

/*
 * Nyckelfältet döljs med CSS men får ALDRIG tas bort ur fältgruppen. Utan det
 * i DOM:en skickas ingen nyckel med i POST, och lock_field_keys() genererar då
 * en ny utifrån etiketten vid varje sparning – döper kunden om ett fält tappar
 * alla gamla inskick kopplingen till sina värden.
 */
$key_field = sub_field_def( 'field_xf_f_key' );
check( 'nyckelfältet finns kvar i fältgruppen', null !== $key_field );
check( 'nyckelfältet är dolt via wrapper-klass', str_contains( $key_field['wrapper']['class'] ?? '', 'xf-hidden-key' ) );
check( 'nyckelfältet är skrivskyddat', ! empty( $key_field['readonly'] ) );

/*
 * 1.1.0: hjälptexten är TILLBAKA. Renderaren stödde den hela tiden – 1.0
 * tog bara bort byggarfältet, och det här testet låste fast borttagningen.
 */
$help_field = sub_field_def( 'field_xf_f_help' );
check( 'hjälptextfältet finns i byggaren', null !== $help_field );
check( 'och skriver till kolumnen help', ( $help_field['name'] ?? '' ) === 'help' );
check( 'etikett och typ finns kvar', null !== sub_field_def( 'field_xf_f_label' ) && null !== sub_field_def( 'field_xf_f_type' ) );
check( 'fälttyperna delas mellan byggaren och kartan', sub_field_def( 'field_xf_f_type' )['choices'] === Relativt_Form::field_type_labels() );

ob_start();
$engine->render_map_box( new WP_Post( 12 ) );
$map = (string) ob_get_clean();

check( 'fältkartan listar alla fält', substr_count( $map, '<tr>' ) === count( $engine->get_fields( 12 ) ) );
check( 'fältkartan visar nyckeln', str_contains( $map, '<code>jagar</code>' ) );
check( 'fältkartan visar fälttypen på svenska', str_contains( $map, 'Val-knappar' ) );
check( 'fältkartan visar villkoret i klartext', str_contains( $map, 'visas om Jag är = foretag' ), $map );
check( 'fältkartan markerar obligatoriska fält', str_contains( $map, 'title="Obligatoriskt"' ) );

echo "\nValidering\n";

$ok = $engine->validate( 12, [
	'jagar'      => 'foretag',
	'namn'       => 'Anna Andersson',
	'foretag'    => 'Exempel AB',
	'epost'      => 'anna@exempel.se',
	'telefon'    => '070-123 45 67',
	'behov'      => 'Rekrytering',
	'meddelande' => "Hej!\nVi söker en konstruktör.",
] );

check( 'giltigt inskick ger inga fel', $ok['errors'] === [], json_encode( $ok['errors'], JSON_UNESCAPED_UNICODE ) );
check( 'val-knappen lagras med sin etikett', value_of( $ok['values'], 'jagar' ) === 'Företag', var_export( value_of( $ok['values'], 'jagar' ), true ) );
check( 'radbrytningar i meddelandet bevaras', str_contains( (string) value_of( $ok['values'], 'meddelande' ), "\n" ) );

$missing = $engine->validate( 12, [ 'jagar' => 'foretag' ] );
check( 'obligatoriska fält flaggas', isset( $missing['errors']['namn'], $missing['errors']['epost'] ) );
check( 'valfria fält flaggas inte', ! isset( $missing['errors']['telefon'], $missing['errors']['foretag'] ) );

$bad_email = $engine->validate( 12, [ 'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'anna@' ] );
check( 'felaktig e-post fångas', isset( $bad_email['errors']['epost'] ) );

$bad_tel = $engine->validate( 12, [ 'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se', 'telefon' => 'ring mig' ] );
check( 'felaktigt telefonnummer fångas', isset( $bad_tel['errors']['telefon'] ) );

echo "\nE-postvalidering\n";

$good_emails = [ 'anna@exempel.se', 'anna.andersson@sub.exempel.co.uk', 'a+tagg@exempel.nu', 'Anna.Andersson@Exempel.SE' ];

/*
 * IDN-adressen kräver PHP-tillägget intl. Motorn hoppar över punycode-
 * översättningen när tillägget saknas, alltså ska testet göra det också –
 * annars mäter det serverns uppsättning i stället för koden. CI installerar
 * intl, så den riktiga vägen testas där.
 */
if ( function_exists( 'idn_to_ascii' ) ) {
	$good_emails[] = 'kontakt@räksmörgås.se';
} else {
	echo "  --   hoppar över IDN-test: PHP-tillägget intl saknas\n";
}
$bad_emails  = [ 'anna@', '@exempel.se', 'anna@exempel', 'anna..a@exempel.se', 'anna.@exempel.se', 'anna@.exempel.se', 'anna@exempel.s', 'anna exempel.se', 'anna@exempel..se', '' ];

foreach ( $good_emails as $email ) {
	check( "godkänner {$email}", $engine->valid_email( $email ) );
}
foreach ( $bad_emails as $email ) {
	check( 'avvisar ' . ( '' === $email ? '(tom)' : $email ), ! $engine->valid_email( $email ) );
}

echo "\nTelefonvalidering\n";

// [inmatning, förväntat normaliserat värde]
$phones = [
	[ '070-123 45 67', '0701234567' ],
	[ '0701234567', '0701234567' ],
	[ '070 123 45 67', '0701234567' ],
	[ '+46 70 123 45 67', '0701234567' ],
	[ '+46701234567', '0701234567' ],
	[ '+46(0)70 123 45 67', '0701234567' ],
	[ '0046701234567', '0701234567' ],
	[ '701234567', '0701234567' ],
	[ '08-12 34 56', '0812 3456' ],
	[ '018-12 34 56', '018123456' ],
	[ '+44 20 7946 0958', '+442079460958' ],
	[ ' 070.123.45.67 ', '0701234567' ],
];

foreach ( $phones as [ $input, $expected ] ) {
	$expected = preg_replace( '/\s+/', '', $expected );
	$actual   = $engine->normalize_phone( $input );
	check( "godkänner {$input}", $actual === $expected, 'fick ' . var_export( $actual, true ) );
}

$bad_phones = [ 'ring mig', '070-ABC', '123', '0', '0000000000', '1111111111', '+4', '070123456789012345', '--', '' ];
foreach ( $bad_phones as $phone ) {
	check( 'avvisar ' . ( '' === $phone ? '(tom)' : $phone ), null === $engine->normalize_phone( $phone ) );
}

$normalised = $engine->validate( 12, [
	'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se', 'telefon' => '+46 (0)70 123 45 67',
] );
check( 'numret sparas normaliserat', value_of( $normalised['values'], 'telefon' ) === '0701234567', (string) value_of( $normalised['values'], 'telefon' ) );

echo "\nURL-validering\n";

// [inmatning, förväntat normaliserat värde]
$urls = [
	[ 'https://exempel.se', 'https://exempel.se' ],
	[ 'http://exempel.se/sida', 'http://exempel.se/sida' ],
	[ 'exempel.se', 'https://exempel.se' ],
	[ 'www.exempel.se', 'https://www.exempel.se' ],
	[ 'linkedin.com/in/anna-andersson', 'https://linkedin.com/in/anna-andersson' ],
	[ '  exempel.se  ', 'https://exempel.se' ],
];

foreach ( $urls as [ $input, $expected ] ) {
	$actual = $engine->normalize_url( $input );
	check( "godkänner {$input}", $actual === $expected, 'fick ' . var_export( $actual, true ) );
}

$bad_urls = [ 'inte en url', 'https://', 'https://bara-ord', 'ftp:///saknar-host', '' ];
foreach ( $bad_urls as $url ) {
	check( 'avvisar ' . ( '' === $url ? '(tom)' : $url ), null === $engine->normalize_url( $url ) );
}

echo "\nMottagaradresser i wp-admin\n";

check( 'godkänner en adress', true === $engine->validate_recipients( true, 'info@exempel.se' ) );
check( 'godkänner flera adresser', true === $engine->validate_recipients( true, 'info@exempel.se, rekrytering@exempel.se' ) );
check( 'godkänner tomt fält', true === $engine->validate_recipients( true, '' ) );
check( 'avvisar adress utan toppdomän', is_string( $engine->validate_recipients( true, 'info@exempel' ) ) );
check( 'pekar ut vilken adress som är fel', str_contains( (string) $engine->validate_recipients( true, 'info@exempel.se, trasig@' ), 'trasig@' ) );

echo "\nVillkorlig visning på servern\n";

$foretag = $engine->validate( 12, [
	'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se',
	'behov' => 'Bemanning', 'onskemal' => 'Söker jobb',
] );
check( 'synligt villkorsfält tas med', value_of( $foretag['values'], 'behov' ) === 'Bemanning' );
check( 'dolt villkorsfält tas INTE med, även om det skickas in', value_of( $foretag['values'], 'onskemal' ) === null );

$kandidat = $engine->validate( 12, [
	'jagar' => 'kandidat', 'namn' => 'Bo', 'epost' => 'bo@b.se',
	'behov' => 'Bemanning', 'onskemal' => 'Spontanansökan',
] );
check( 'omvänt villkor släpper igenom rätt fält', value_of( $kandidat['values'], 'onskemal' ) === 'Spontanansökan' );
check( 'och stänger ute det andra', value_of( $kandidat['values'], 'behov' ) === null );

/*
 * Kunden skriver etiketten i wp-admin istället för det tekniska värdet.
 * OBS flush: utan den mäter testet definitionscachen från tidigare anrop,
 * inte den ändrade definitionen – och går grönt av fel skäl.
 */
$GLOBALS['__form']['xf_fields'][5]['cond_value'] = 'Företag';
Relativt_Form::flush_fields_cache();
$label_cond = $engine->validate( 12, [ 'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se', 'behov' => 'Interim' ] );
check( 'villkor skrivet med den synliga etiketten fungerar', value_of( $label_cond['values'], 'behov' ) === 'Interim' );
$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nSäkerhet\n";

$injected = $engine->validate( 12, [ 'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se', 'behov' => 'Gratis lån' ] );
check( 'påhittat värde i rullistan avvisas', isset( $injected['errors']['behov'] ) );

$xss = $engine->validate( 12, [
	'jagar' => 'foretag', 'namn' => '<script>alert(1)</script>Anna',
	'epost' => 'a@b.se', 'meddelande' => '<img src=x onerror=alert(1)>',
] );
check( 'html i namnet saneras bort', ! str_contains( (string) value_of( $xss['values'], 'namn' ), '<script' ) );
check( 'html i meddelandet saneras bort', ! str_contains( (string) value_of( $xss['values'], 'meddelande' ), '<img' ) );

$long = $engine->validate( 12, [ 'jagar' => 'foretag', 'namn' => str_repeat( 'a', 2000 ), 'epost' => 'a@b.se' ] );
check( 'orimligt långa textfält kapas', mb_strlen( (string) value_of( $long['values'], 'namn' ) ) === 500 );

$sig_a = call( $engine, 'sign', [ '12|1000' ] );
$sig_b = call( $engine, 'sign', [ '12|1001' ] );
check( 'signaturen skiljer per tidsstämpel', $sig_a !== $sig_b );
check( 'signaturen är stabil', $sig_a === call( $engine, 'sign', [ '12|1000' ] ) );

$GLOBALS['__transients'] = [];
$_SERVER['REMOTE_ADDR']  = '198.51.100.7';
$blocked = 0;
for ( $i = 0; $i < 8; $i++ ) {
	if ( call( $engine, 'rate_limited' ) ) {
		$blocked++;
	}
}
check( 'frekvensspärren slår till efter fem försök', 3 === $blocked, "blockerade {$blocked}" );

echo "\nMottagarrouting\n";

[ $to, $subject ] = call( $engine, 'resolve_recipient', [ 12, $foretag['values'] ] );
check( 'företag går till standardmottagaren', $to === 'info@exempel.se', $to );
check( 'och får standardämnet', $subject === 'Nytt meddelande från "Exempel AB"', $subject );

[ $to2, $subject2 ] = call( $engine, 'resolve_recipient', [ 12, $kandidat['values'] ] );
check( 'kandidat routas om av regeln', $to2 === 'rekrytering@exempel.se', $to2 );
check( 'och får regelns ämnesrad', $subject2 === 'Ny kandidat från webbplatsen', $subject2 );

// Regel skriven med det tekniska värdet istället för etiketten.
$GLOBALS['__form']['xf_rules'][0]['value'] = 'kandidat';
[ $to3 ] = call( $engine, 'resolve_recipient', [ 12, $kandidat['values'] ] );
check( 'regel skriven med tekniskt värde träffar också', $to3 === 'rekrytering@exempel.se', $to3 );
$GLOBALS['__form'] = xf_test_form();

// Ämnesrad med fältnyckel.
$GLOBALS['__form']['xf_subject'] = 'Nytt från {namn} ({jagar})';
[ , $subject4 ] = call( $engine, 'resolve_recipient', [ 12, $foretag['values'] ] );
check( 'fältnycklar i ämnesraden byts ut', $subject4 === 'Nytt från Anna (Företag)', $subject4 );
$GLOBALS['__form'] = xf_test_form();

// Ämnet byggs av besökardata. Radbrytningar (header-injektion) får inte ut.
$GLOBALS['__form']['xf_subject'] = 'Meddelande: {namn}';
$injected = [ [ 'key' => 'namn', 'label' => 'Namn', 'type' => 'textarea', 'value' => "Anna\r\nBcc: offer@exempel.se\nX-Spam: 1", 'raw' => '' ] ];
[ , $subject5 ] = call( $engine, 'resolve_recipient', [ 12, $injected ] );
check( 'radbrytningar i ämnesraden tas bort', ! preg_match( '/[\r\n]/', $subject5 ), json_encode( $subject5 ) );
check( 'resten av texten finns kvar', str_starts_with( $subject5, 'Meddelande: Anna' ) && str_contains( $subject5, 'Bcc: offer@exempel.se' ), $subject5 );
$GLOBALS['__form'] = xf_test_form();

echo "\nMail\n";

$GLOBALS['__mail'] = [];
$meta = call( $engine, 'collect_meta', [ 12, [
	'page' => 'https://exempel.se/kontakt/',
	'utm'  => [ 'utm_source' => 'google', 'utm_medium' => 'cpc', 'landing' => 'https://exempel.se/', 'referrer' => '' ],
] ] );
call( $engine, 'send_mail', [ 12, $foretag['values'], $meta ] );

$mail = $GLOBALS['__mail'][0] ?? null;
check( 'ett mail skickas', null !== $mail );
check( 'till rätt mottagare', $mail && $mail['to'] === [ 'info@exempel.se' ] );

$headers = implode( "\n", $mail['headers'] ?? [] );
check( 'Från-adressen ligger på egen domän', str_contains( $headers, 'From: Exempel AB <info@exempel.se>' ) );
check( 'Svara-till pekar på BESÖKAREN, inte på oss', str_contains( $headers, 'Reply-To: a@b.se' ), $headers );
check( 'mailet skickas som HTML', str_contains( $headers, 'text/html' ) );

$body = $mail['body'] ?? '';
check( 'ifyllda fälts etiketter finns i mailet', str_contains( $body, 'Namn' ) && str_contains( $body, 'E-post' ) );
check( 'tomma fälts etiketter utelämnas', ! str_contains( $body, 'Meddelande' ) );
check( 'värden finns i mailet', str_contains( $body, 'Anna' ) );
check( 'tomma fält utelämnas', ! str_contains( $body, 'Telefon' ) );
check( 'kampanjkällan följer med', str_contains( $body, 'google' ) && str_contains( $body, 'cpc' ) );
check( 'metadatan är på svenska, inte råa nycklar', str_contains( $body, 'Kampanjkälla' ) && str_contains( $body, 'Kanal' ) );
check( 'inga utm_-nycklar läcker ut i mailet', ! str_contains( $body, 'utm_source' ) && ! str_contains( $body, 'utm_medium' ) );
check( 'landningssida dubbleras inte', substr_count( $body, 'Landningssida' ) === 1 );
check( 'datum och tid har svenska etiketter', str_contains( $body, 'Datum' ) && str_contains( $body, 'Tid' ) );

// URL-fält ska renderas som en klickbar länk, inte som ren text.
$url_values   = array_merge( $foretag['values'], [
	[ 'key' => 'linkedin', 'label' => 'LinkedIn-profil', 'type' => 'url', 'value' => 'https://linkedin.com/in/anna' ],
] );
$url_body     = call( $engine, 'mail_body', [ 12, $url_values, $meta ] );
check( 'URL-fältet blir en klickbar länk', str_contains( $url_body, '<a href="https://linkedin.com/in/anna"' ), $url_body );
check( 'länktexten visar hela adressen', str_contains( $url_body, '>https://linkedin.com/in/anna</a>' ) );
check( 'användaragenten heter Webbläsare', $engine->meta_label( 'ua' ) === 'Webbläsare' );
check( 'okänd nyckel faller tillbaka på sig själv', $engine->meta_label( 'nagot_okant' ) === 'nagot_okant' );
check( 'skickat-från-sidan följer med', str_contains( $body, 'exempel.se/kontakt' ) );

$GLOBALS['__form']['xf_log_ip'] = 0;
$_SERVER['REMOTE_ADDR']         = '198.51.100.7';
$meta_no_ip = call( $engine, 'collect_meta', [ 12, [] ] );
check( 'IP-loggning kan stängas av', '' === $meta_no_ip['ip'] );
$GLOBALS['__form'] = xf_test_form();

echo "\nRendering\n";

$render = $ref->getMethod( 'render_form' );
xf_accessible( $render );
$html = $render->invoke( $engine, 12, [ 'jagar' => 'kandidat' ], '' );

check( 'shortcode-attributet förväljer rätt radio', str_contains( $html, 'value="kandidat" checked="checked"' ) );

// GA4:s förbättrade mätning läser id och name på <form> som form_id/form_name.
check( '<form> får stabilt id baserat på post-ID', str_contains( $html, '<form class="xf-form" id="relativt-formular-12" name="Kontaktformulär"' ) );
$html_again = $render->invoke( $engine, 12, [], '' );
check( 'samma formulär en gång till på sidan får unikt id', str_contains( $html_again, 'id="relativt-formular-12-2"' ) && ! str_contains( $html_again, 'id="relativt-formular-12"' ) );
$html_third = $render->invoke( $engine, 12, [], '' );
check( 'tredje förekomsten får löpnummer 3', str_contains( $html_third, 'id="relativt-formular-12-3"' ) );

/*
 * Regression 2026-08-12. Villkorsfälten renderades ALLTID dolda och gjordes
 * synliga först av JS. Laddades inte JS syntes de aldrig – och kunden såg ett
 * formulär med en rullista som spårlöst försvunnit. Villkoren utvärderas nu
 * på servern utifrån förval, så rätt fält är synligt redan vid första
 * målningen. JS behövs bara när besökaren BYTER val.
 */
check(
	'villkorsfält som matchar förvalet renderas SYNLIGT utan JS',
	str_contains( $html, 'data-xf-cond-field="jagar" data-xf-cond-value="kandidat"><label' ),
	'fältet för kandidat borde vara synligt när förvalet är kandidat'
);
check(
	'villkorsfält som inte matchar renderas dolt',
	str_contains( $html, 'data-xf-cond-field="jagar" data-xf-cond-value="foretag" hidden' )
);

$html_foretag = $render->invoke( $engine, 12, [ 'jagar' => 'foretag' ], '' );
check(
	'omvänt förval vänder på vilket fält som är dolt',
	str_contains( $html_foretag, 'data-xf-cond-value="kandidat" hidden' )
	&& ! str_contains( $html_foretag, 'data-xf-cond-value="foretag" hidden' )
);

$html_default = $render->invoke( $engine, 12, [], '' );
check(
	'utan förval styr fältets standardvärde vad som visas',
	str_contains( $html_default, 'data-xf-cond-value="kandidat" hidden' ),
	'standardvärdet för Jag är är foretag, alltså ska kandidatfältet vara dolt'
);
check( 'honungsfällan finns med', str_contains( $html, 'name="xf_website"' ) );
/*
 * Knappen ska INTE bära temaklasser som standard. Motorn måste fungera på en
 * sajt utan sidbyggare; sajter som vill ärva sitt eget knapputseende skjuter
 * in sina klasser via filtren i stället.
 */
check( 'knappen bär bara sin egen klass som standard', str_contains( $html, 'class="xf-submit"' ) );
check( 'inga temaklasser läcker in i standardmarkeringen', ! str_contains( $html, 'ct-text-block' ) && ! str_contains( $html, 'ct-fancy-icon' ) );
check( 'ikonen ritas ut', str_contains( $html, '<svg' ) && str_contains( $html, 'xf-submit-icon' ) );
check( 'REST-roten ligger på roten', str_contains( $html, 'data-xf-rest=' ) );
check( 'tack-rutan är dold från start och fokuserbar för JS', str_contains( $html, 'class="xf-thanks" role="status" aria-live="polite" tabindex="-1" hidden' ) );

echo "\nTillgänglighet i markupen\n";

check( 'obligatoriska fält bär data-xf-required', str_contains( $html, 'data-xf-key="namn" data-xf-required="1"' ) );
check( 'valfria fält gör det inte', ! str_contains( $html, 'data-xf-key="foretag" data-xf-required' ) );
check( 'val-knappsgruppen får sitt namn via aria-labelledby', (bool) preg_match( '/role="radiogroup" aria-labelledby="[^"]+-jagar-label"/', $html ) );
check( 'hjälptexten renderas med id', (bool) preg_match( '/class="xf-help" id="[^"]+-meddelande-help">Berätta gärna kort/', $html ) );
check( 'felraden renderas med id', (bool) preg_match( '/class="xf-error" id="[^"]+-namn-error"/', $html ) );

echo "\nVisa etikett\n";

/*
 * Nytt i 1.3.0. "Visa etikett" döljer etiketten VISUELLT – den ska aldrig
 * försvinna ur markupen, annars tappar fältet sitt tillgängliga namn för
 * skärmläsare (och gruppfältens aria-labelledby pekar på ingenting).
 */
check( 'formulär utan show_label-nyckel visar etiketterna som förut', ! str_contains( $html, 'xf-sr-only' ) );

$GLOBALS['__form']['xf_fields'][] = [
	'type' => 'text', 'key' => 'smeknamn', 'label' => 'Smeknamn', 'show_label' => 0,
];
$GLOBALS['__form']['xf_fields'][] = [
	'type' => 'checkbox', 'key' => 'nyhetsbrev', 'label' => 'Jag vill ha nyhetsbrevet', 'show_label' => 0,
];
$GLOBALS['__form']['xf_fields'][] = [
	'type' => 'radio', 'key' => 'sprak', 'label' => 'Språk', 'choices' => "sv : Svenska\nen : Engelska", 'show_label' => 0,
];
Relativt_Form::flush_fields_cache();
$html_no_labels = $render->invoke( $engine, 12, [], '' );

check(
	'textfält: etiketten får xf-sr-only men ligger kvar med sitt for-attribut',
	(bool) preg_match( '/<label class="xf-label xf-sr-only" for="[^"]+-smeknamn">Smeknamn<\/label>/', $html_no_labels )
);
check(
	'kryssruta: etikettexten döljs visuellt men finns kvar i klickytan',
	str_contains( $html_no_labels, '<span class="xf-check-text xf-sr-only">Jag vill ha nyhetsbrevet</span>' )
);
check(
	'gruppfält (radio): aria-labelledby pekar fortfarande på den nu dolda etiketten',
	(bool) preg_match( '/role="radiogroup" aria-labelledby="([^"]+-sprak-label)"/', $html_no_labels, $m )
		&& str_contains( $html_no_labels, '<span class="xf-label xf-sr-only" id="' . $m[1] . '">Språk' )
);

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

// get_fields(): bakåtkompatibel standard + explicit av/på.
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'text', 'key' => 'utan_falt', 'label' => 'Utan fält' ];
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'text', 'key' => 'pa', 'label' => 'På', 'show_label' => 1 ];
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'text', 'key' => 'av', 'label' => 'Av', 'show_label' => 0 ];
Relativt_Form::flush_fields_cache();

$by_key = [];
foreach ( $engine->get_fields( 12 ) as $f ) {
	$by_key[ $f['key'] ] = $f;
}
check( 'fält sparade före 1.3.0 (ingen nyckel alls) default:ar till visad etikett', $by_key['utan_falt']['show_label'] === true );
check( 'explicit påslagen etikett', $by_key['pa']['show_label'] === true );
check( 'explicit avslagen etikett', $by_key['av']['show_label'] === false );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

// Export/import: inställningen ska följa med i vitlistan, inte tystas ner.
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'text', 'key' => 'av2', 'label' => 'Av2', 'show_label' => 0 ];
Relativt_Form::flush_fields_cache();
$payload_sl = Relativt_Form_Portability::instance()->build_payload( 12 );
$row_av2    = null;
foreach ( $payload_sl['settings']['xf_fields'] as $row ) {
	if ( ( $row['key'] ?? '' ) === 'av2' ) {
		$row_av2 = $row;
	}
}
check( 'show_label finns med i exportens vitlista', null !== $row_av2 && array_key_exists( 'show_label', $row_av2 ) );
check( 'och värdet är avstängt', 0 === (int) ( $row_av2['show_label'] ?? 1 ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

/* =============================================================================
 * Paketeringen
 *
 * Det som skiljer ett plugin från en lös fil: att stilmall och skript följer
 * med, att temakopplingen går att styra utifrån, och att ett formulär kan
 * flyttas till nästa sajt.
 * ========================================================================== */

echo "\nStilmall och skript\n";

$engine->register_assets();
$assets = $GLOBALS['__assets'];

check( 'stilmallen registreras ur pluginmappen', str_contains( (string) ( $assets['style:relativt-formular'] ?? '' ), 'assets/css/relativt-formular.css' ) );
check( 'skriptet registreras ur pluginmappen', str_contains( (string) ( $assets['script:relativt-formular']['src'] ?? '' ), 'assets/js/relativt-formular.js' ) );
check( 'skriptet läggs i sidfoten', true === ( $assets['script:relativt-formular']['footer'] ?? false ) );
check( 'båda köas som standard', ! empty( $assets['enq:style:relativt-formular'] ) && ! empty( $assets['enq:script:relativt-formular'] ) );

echo "\nFilter mot temat\n";

add_filter( 'relativt_form_submit_class', static fn( $c ) => trim( $c . ' btn' ) );
add_filter( 'relativt_form_submit_text_class', static fn( $c ) => trim( $c . ' ct-text-block' ) );
$themed = $render->invoke( $engine, 12, [], '' );

check( 'sajten kan skjuta in sin knappklass', str_contains( $themed, 'class="xf-submit btn"' ) );
check( 'och sin klass på knapptexten', str_contains( $themed, 'class="xf-submit-text ct-text-block"' ) );
remove_all_filters( 'relativt_form_submit_class' );
remove_all_filters( 'relativt_form_submit_text_class' );

add_filter( 'relativt_form_submit_icon', static fn() => '' );
check( 'ikonen kan tas bort helt', ! str_contains( $render->invoke( $engine, 12, [], '' ), 'xf-submit-icon' ) );
remove_all_filters( 'relativt_form_submit_icon' );

/*
 * Ikonväljaren (1.10.0). Förvalet måste vara exakt den pil knappen alltid haft
 * – annars ändras utseendet på alla befintliga formulär vid uppdateringen.
 */
echo "\nIkonväljaren\n";

$old_arrow = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 -960 960 960" fill="currentColor" aria-hidden="true"><path d="m531.69-480-184-184L376-692.31 588.31-480 376-267.69 347.69-296l184-184Z"/></svg>';
check( 'formulär utan val får samma pil som förut, byte för byte', str_contains( $render->invoke( $engine, 12, [], '' ), '<span class="xf-submit-icon" aria-hidden="true">' . $old_arrow . '</span>' ) );

$GLOBALS['__form']['xf_submit_icon'] = 'send';
$html_send = $render->invoke( $engine, 12, [], '' );
check( 'vald Lucide-ikon ritas ut', str_contains( $html_send, 'xf-submit-icon' ) && str_contains( $html_send, 'viewBox="0 0 24 24"' ) );
check( 'och ersätter pilen', ! str_contains( $html_send, 'viewBox="0 -960 960 960"' ) );
check( 'Lucide-ikonen är linjer som ärver knappens färg', str_contains( $html_send, 'fill="none" stroke="currentColor"' ) );

$GLOBALS['__form']['xf_submit_icon'] = 'none';
check( 'Ingen ikon ritar ingen ikon alls', ! str_contains( $render->invoke( $engine, 12, [], '' ), 'xf-submit-icon' ) );
check( 'men knappen och dess text finns kvar', str_contains( $render->invoke( $engine, 12, [], '' ), 'class="xf-submit-text"' ) );

$GLOBALS['__form']['xf_submit_icon'] = '"><script>alert(1)</script>';
$html_bad = $render->invoke( $engine, 12, [], '' );
check( 'okänt värde faller tillbaka på standardpilen', str_contains( $html_bad, $old_arrow ) );
check( 'och släpper aldrig in värdet i HTML:en', ! str_contains( $html_bad, 'alert(1)' ) );

$GLOBALS['__form']['xf_submit_icon'] = [ 'send' ];
check( 'ett icke-strängvärde (array) faller tillbaka på standardpilen', str_contains( $render->invoke( $engine, 12, [], '' ), $old_arrow ) );

// Filtret är kvar: det får valet som utgångsvärde, nyckeln som tredje argument, och vinner.
$GLOBALS['__form']['xf_submit_icon'] = 'mail';
$seen = [];
add_filter(
	'relativt_form_submit_icon',
	static function ( $svg, $form_id, $key = '' ) use ( &$seen ) {
		$seen = [ 'svg' => $svg, 'form' => $form_id, 'key' => $key ];
		return $svg;
	},
	10,
	3
);
$render->invoke( $engine, 12, [], '' );
check( 'filtret får det valda SVG:t', str_contains( (string) ( $seen['svg'] ?? '' ), 'viewBox="0 0 24 24"' ) );
check( 'och formulärets id och ikonens nyckel', 12 === ( $seen['form'] ?? 0 ) && 'mail' === ( $seen['key'] ?? '' ) );
remove_all_filters( 'relativt_form_submit_icon' );

add_filter( 'relativt_form_submit_icon', static fn() => '<svg viewBox="0 0 1 1"><path d="M0 0"/></svg>' );
check( 'en sajts eget filter vinner fortfarande över valet', str_contains( $render->invoke( $engine, 12, [], '' ), 'M0 0' ) );
remove_all_filters( 'relativt_form_submit_icon' );

$GLOBALS['__form'] = xf_test_form();

// Biblioteket i sig.
$keys = Relativt_Form_Icons::keys();
check( 'standard och ingen ikon kommer först i väljaren', array_slice( array_keys( Relativt_Form_Icons::choices() ), 0, 2 ) === [ 'standard', 'none' ] );
check( 'väljaren och biblioteket har samma nycklar', array_keys( Relativt_Form_Icons::choices() ) === $keys );
check( 'biblioteket har ett rimligt urval', count( $keys ) >= 30 );
check( 'nycklarna är bara gemener, siffror och bindestreck', 0 === count( array_filter( $keys, static fn( $k ) => ! preg_match( '/^[a-z0-9-]+$/', $k ) ) ) );
check( 'varje ikon har en etikett', 0 === count( array_filter( Relativt_Form_Icons::choices(), static fn( $l ) => '' === trim( $l ) ) ) );

/*
 * wp_kses är en stubb i testriggen och släpper allt, så vitlistan prövas här
 * på riktigt: varje tagg och attribut i varje ikon måste finnas i
 * svg_kses(), annars ritar WordPress en trasig ikon på en riktig sajt utan
 * att något test märker det.
 */
$kses = new ReflectionMethod( Relativt_Form::class, 'svg_kses' );
xf_accessible( $kses );
$allowed = $kses->invoke( null );

$bad = [];
foreach ( $keys as $key ) {
	$svg = Relativt_Form_Icons::svg( $key );
	if ( '' === $svg ) {
		continue;
	}
	$dom = new DOMDocument();
	if ( ! @$dom->loadXML( $svg ) ) {
		$bad[] = "{$key}: ogiltig XML";
		continue;
	}
	foreach ( $dom->getElementsByTagName( '*' ) as $el ) {
		$tag = strtolower( $el->tagName );
		if ( ! isset( $allowed[ $tag ] ) ) {
			$bad[] = "{$key}: <{$tag}> saknas i svg_kses";
			continue;
		}
		foreach ( $el->attributes as $attr ) {
			$name = strtolower( $attr->name );
			// xmlns och viewBox är de enda som skiftar skiftläge/namnrymd i DOM.
			if ( empty( $allowed[ $tag ][ $name ] ) ) {
				$bad[] = "{$key}: {$tag}[{$name}] saknas i svg_kses";
			}
		}
	}
}
check( 'varje ikon klarar svg_kses (inga strippade taggar eller attribut)', [] === $bad, implode( '; ', $bad ) );
check( 'inga ikoner innehåller script eller händelser', 0 === count( array_filter( $keys, static fn( $k ) => (bool) preg_match( '/<script|\son[a-z]+=/i', Relativt_Form_Icons::svg( $k ) ) ) ) );
check( 'inga ikoner hårdkodar en färg', 0 === count( array_filter( $keys, static fn( $k ) => (bool) preg_match( '/(fill|stroke)="(?!none|currentColor)/', Relativt_Form_Icons::svg( $k ) ) ) ) );

$picker = Relativt_Form_Icons::picker_css( Relativt_Form::ICON_FIELD_KEY );
check( 'väljarens CSS riktas mot ikonfältet', str_contains( $picker, '[data-key="field_xf_submit_icon"]' ) );
check( 'och har en mask för varje ikon', count( $keys ) === substr_count( $picker, 'input[value="' ) );
check( 'väljaren kräver inget JavaScript', ! str_contains( $picker, '<script' ) );

// Export/import: nyckeln följer med, SVG-kod gör det aldrig.
$GLOBALS['__form']['xf_submit_icon'] = 'rocket';
check( 'ikonvalet följer med i exporten', 'rocket' === ( Relativt_Form_Portability::instance()->build_payload( 12 )['settings']['xf_submit_icon'] ?? '' ) );
$GLOBALS['__form'] = xf_test_form();
$clean_icon = new ReflectionMethod( Relativt_Form_Portability::class, 'clean' );
xf_accessible( $clean_icon );
check( 'och en riggad importfil kan inte smuggla in markup', ! str_contains( (string) $clean_icon->invoke( Relativt_Form_Portability::instance(), '<svg onload=alert(1)>', 'key' ), '<' ) );
check( 'ikonfilen och licensen följer med i zip-filen', str_contains( (string) file_get_contents( __DIR__ . '/../build/build.php' ), "'includes/class-relativt-form-icons.php'" ) && str_contains( (string) file_get_contents( __DIR__ . '/../build/build.php' ), "'includes/LUCIDE-LICENSE.txt'" ) );
check( 'Lucides licens finns i repot', str_contains( (string) file_get_contents( __DIR__ . '/../includes/LUCIDE-LICENSE.txt' ), 'ISC License' ) );

echo "\nLänkspärr\n";

/*
 * Länkspam är den vanligaste sortens skräp som tar sig förbi honungsfälla
 * och tidsspärr. Tre länkar är okej – ett riktigt ärende kan innehålla någon
 * enstaka – men fyra avvisas. Filtret kan höja eller stänga av taket.
 */
$base = [ 'jagar' => 'foretag', 'namn' => 'Anna', 'epost' => 'a@b.se' ];

$spam = $engine->validate( 12, $base + [ 'meddelande' => 'Kolla https://a.se https://b.se www.c.se och https://d.se' ] );
check( 'fyra länkar i meddelandet avvisas', isset( $spam['errors']['meddelande'] ) );

$ok_links = $engine->validate( 12, $base + [ 'meddelande' => 'Se https://a.se, https://b.se och www.c.se för exempel.' ] );
check( 'tre länkar släpps igenom', ! isset( $ok_links['errors']['meddelande'] ) );

add_filter( 'relativt_form_max_links', static fn() => 0 );
$off = $engine->validate( 12, $base + [ 'meddelande' => 'https://a.se https://b.se https://c.se https://d.se https://e.se' ] );
check( 'taket kan stängas av med filtret', ! isset( $off['errors']['meddelande'] ) );
remove_all_filters( 'relativt_form_max_links' );

echo "\nDatum\n";

/*
 * Formatet räcker inte: 2026-13-45 matchar \d{4}-\d{2}-\d{2}. Webbläsarens
 * datumfält skickar aldrig sådant, men REST-rutten är öppen för vem som helst.
 */
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'date', 'key' => 'datum', 'label' => 'Datum' ];
Relativt_Form::flush_fields_cache();

check( 'datum som inte finns i kalendern avvisas', isset( $engine->validate( 12, $base + [ 'datum' => '2026-13-45' ] )['errors']['datum'] ) );
check( '30 februari likaså', isset( $engine->validate( 12, $base + [ 'datum' => '2026-02-30' ] )['errors']['datum'] ) );
$ok_date = $engine->validate( 12, $base + [ 'datum' => '2026-02-27' ] );
check( 'riktiga datum släpps igenom', ! isset( $ok_date['errors']['datum'] ) && value_of( $ok_date['values'], 'datum' ) === '2026-02-27' );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nBesökartexterna\n";

check( 'standardtexterna finns', $engine->messages()['required'] === 'Fyll i detta fält.' );

add_filter( 'relativt_form_messages', static fn( $m ) => array_merge( $m, [ 'required' => 'This field is required.' ] ) );
check( 'filtrerad text används i valideringen', ( $engine->validate( 12, [ 'jagar' => 'foretag' ] )['errors']['namn'] ?? '' ) === 'This field is required.' );

// Ett halvtrasigt filter får inte kunna tysta ett meddelande.
add_filter( 'relativt_form_messages', static fn( $m ) => array_merge( $m, [ 'email' => '', 'okand_nyckel' => 'x' ] ) );
$msgs = $engine->messages();
check( 'tom text ur filtret ignoreras', $msgs['email'] === 'Kontrollera e-postadressen.' );
check( 'okända nycklar släpps inte in', ! isset( $msgs['okand_nyckel'] ) );
remove_all_filters( 'relativt_form_messages' );

echo "\nCSV-exporten\n";

/*
 * Formelinjektion: en cell som börjar med = + - @ exekveras som formel när
 * kunden öppnar filen i Excel. Cellen är besökardata och ska läsas som text.
 */
$guard = new ReflectionMethod( Relativt_Form::class, 'csv_guard' );
xf_accessible( $guard );

check( 'formelceller ofarliggörs', $guard->invoke( null, '=HYPERLINK("https://ond.se")' ) === "'" . '=HYPERLINK("https://ond.se")' );
check( 'plus, minus och snabel-a likaså', $guard->invoke( null, '+46701234567' ) === "'+46701234567" && $guard->invoke( null, '-1' ) === "'-1" && $guard->invoke( null, '@evil' ) === "'@evil" );
check( 'vanlig text lämnas orörd', $guard->invoke( null, 'Anna Andersson' ) === 'Anna Andersson' );
check( 'även svenska tecken', $guard->invoke( null, 'Örjan Ärlig' ) === 'Örjan Ärlig' );

echo "\nKonfiguration till JS\n";

/*
 * Skriptet får sina texter, sitt länktak och sitt samtyckesläge från PHP via
 * relativtFormConfig – det är så klient och server hålls i takt.
 */
/** Registrerar om och plockar ut den avkodade konfigurationen ur inline-skriptet. */
function xf_read_config(): array {
	$GLOBALS['__assets'] = [];
	Relativt_Form::instance()->register_assets();
	$inline = implode( "\n", $GLOBALS['__assets']['inline:relativt-formular'] ?? [] );
	preg_match( '/window\.relativtFormConfig = (\{.*\});/s', $inline, $m );
	$config = json_decode( $m[1] ?? '', true );
	return is_array( $config ) ? $config : [];
}

$config = xf_read_config();

check( 'konfigurationen skrivs före skriptet', [] !== $config );
check( 'meddelandena följer med till JS', ( $config['messages']['required'] ?? '' ) === 'Fyll i detta fält.' );
check( 'länktaket följer med', 3 === ( $config['maxLinks'] ?? 0 ) );
check( 'standardläget för kampanjkakan är auto', 'auto' === ( $config['utmCookie'] ?? '' ) );
check( 'utan cookie-plugin skickas ingen rccCookie', ! isset( $config['rccCookie'] ) );

add_filter( 'relativt_form_utm_cookie', static fn() => 'never' );
check( 'samtyckesläget kan filtreras', 'never' === ( xf_read_config()['utmCookie'] ?? '' ) );
remove_all_filters( 'relativt_form_utm_cookie' );

echo "\nKampanjkakan och samtycke (1.7.0)\n";

$cats = $config['consentCategories'] ?? [];
check( 'samtyckeskategorierna följer med till JS', [ 'statistics', 'marketing' ] === ( $cats['attribution'] ?? null ) && [ 'marketing' ] === ( $cats['clickIds'] ?? null ) );
check( 'klick-id kräver bara marknadsföring som standard', [ 'marketing' ] === $engine->consent_categories()['click_ids'] );
check( 'utan WP Consent API skickas ingen wpConsentApi', ! isset( $config['wpConsentApi'] ) );

add_filter( 'relativt_form_consent_categories', static fn( $c ) => array_merge( $c, [ 'attribution' => [ 'Statistics-Anonymous', 'statistics', 'statistics', '<>', 42 ] ] ) );
$cats = xf_read_config()['consentCategories'] ?? [];
check( 'kategorierna kan filtreras del för del', [ 'statistics-anonymous', 'statistics' ] === ( $cats['attribution'] ?? null ) && [ 'marketing' ] === ( $cats['clickIds'] ?? null ), wp_json_encode( $cats ) );
remove_all_filters( 'relativt_form_consent_categories' );

add_filter( 'relativt_form_consent_categories', static fn( $c ) => [ 'click_ids' => [] ] );
$cats = $engine->consent_categories();
check( 'en tom lista är ett giltigt val (sparas aldrig)', [] === $cats['click_ids'] );
check( 'en saknad del behåller standardvärdet', [ 'statistics', 'marketing' ] === $cats['attribution'] );
remove_all_filters( 'relativt_form_consent_categories' );

add_filter( 'relativt_form_consent_categories', static fn( $c ) => 'marketing' );
check( 'ett filter som inte returnerar en lista ger standardvärdena', Relativt_Form::CONSENT_CATEGORIES === $engine->consent_categories() );
remove_all_filters( 'relativt_form_consent_categories' );

add_filter( 'relativt_form_consent_categories', static fn( $c ) => [ 'attribution' => 'statistics', 'click_ids' => null ] );
check( 'delar som inte är listor behåller standardvärdet', Relativt_Form::CONSENT_CATEGORIES === $engine->consent_categories() );
remove_all_filters( 'relativt_form_consent_categories' );

echo "\nWP Consent API (1.7.0)\n";

check( 'pluginet förklarar sig kompatibelt med WP Consent API', (bool) apply_filters( 'wp_consent_api_registered_relativt-formular/relativt-formular.php', false ) );
check( 'kakan registreras på plugins_loaded', in_array( 'register_cookie_info', hooked_methods( 'plugins_loaded' ), true ) );

$GLOBALS['__cookie_info'] = [];
$engine->register_cookie_info();
check( 'utan WP Consent API registreras ingenting, och inget går sönder', [] === $GLOBALS['__cookie_info'] );

if ( ! function_exists( 'wp_add_cookie_info' ) ) {
	function wp_add_cookie_info( ...$args ) { $GLOBALS['__cookie_info'][] = $args; }
}
if ( ! function_exists( 'wp_has_consent' ) ) {
	function wp_has_consent( $category ) { return false; }
}

check( 'med WP Consent API får JS veta det', true === ( xf_read_config()['wpConsentApi'] ?? null ) );

$engine->register_cookie_info();
$info = $GLOBALS['__cookie_info'][0] ?? [];
check( 'kakan registreras med namn och avsändare', 'xf_src' === ( $info[0] ?? '' ) && 'Relativt Formulär' === ( $info[1] ?? '' ) );
check( 'under statistik – den lägsta nivå där den alls skrivs', 'statistics' === ( $info[2] ?? '' ) );
check( 'med livslängd och syfte', '90 dagar' === ( $info[3] ?? '' ) && str_contains( (string) ( $info[4] ?? '' ), 'UTM-parametrar' ) );
check( 'beskrivningen säger att klick-id kräver marknadsföring', str_contains( (string) ( $info[4] ?? '' ), 'gclid, fbclid) sparas bara med samtycke till marketing' ) );

$GLOBALS['__cookie_info'] = [];
add_filter( 'relativt_form_consent_categories', static fn( $c ) => [ 'attribution' => [ 'marketing' ], 'click_ids' => [] ] );
$engine->register_cookie_info();
$info = $GLOBALS['__cookie_info'][0] ?? [];
check( 'kategorin följer filtret', 'marketing' === ( $info[2] ?? '' ) );
check( 'och beskrivningen likaså', str_contains( (string) ( $info[4] ?? '' ), 'sparas aldrig' ) );
remove_all_filters( 'relativt_form_consent_categories' );
$GLOBALS['__cookie_info'] = [];

echo "\nREST-inskicksflödet\n";

/** En komplett, giltig nyttolast – testerna byter ut det de vill bryta. */
function xf_submit_body( array $extra = [] ): array {
	$engine = Relativt_Form::instance();
	$ts     = time() - 10;

	return array_merge( [
		'form'       => 12,
		'fields'     => [ 'jagar' => 'foretag', 'namn' => 'Anna Andersson', 'epost' => 'anna@exempel.se' ],
		'nonce'      => 'giltig',
		'ts'         => $ts,
		'sig'        => call( $engine, 'sign', [ '12|' . $ts ] ),
		'xf_website' => '',
		'utm'        => [ 'utm_source' => 'google' ],
		'page'       => 'https://exempel.se/kontakt/',
	], $extra );
}

$GLOBALS['__transients'] = [];
$GLOBALS['__mail']       = [];
$GLOBALS['__posts']      = [];
$_SERVER['REMOTE_ADDR']  = '203.0.113.9';

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'giltigt inskick svarar 200 ok', 200 === $res->status && true === ( $res->data['ok'] ?? false ) );
check( 'inskicket sparas', 1 === count( $GLOBALS['__posts'] ) );
check( 'mailet skickas', 1 === count( $GLOBALS['__mail'] ) );
check( 'tacktexten följer med i svaret', ( $res->data['title'] ?? '' ) === 'Tack för ditt meddelande!' );
check( 'utan tack-sida skickas ingen redirect', ! isset( $res->data['redirect'] ) );
// 1.18.0: utan Relativt Cookie Consent sparas inget cookie-samtycke (riggen definierar det först under 1.8.0).
check( 'utan Relativt Cookie Consent sparas inget cookie-samtycke', ! defined( 'RCC_VERSION' ) && [] === array_filter( $GLOBALS['__saved_meta'], static fn( $m ) => array_key_exists( Relativt_Form::COOKIE_CONSENT_META, $m ) ) );
check( 'och metodens svar är null', null === $engine->cookie_consent_record( 12 ) );
check( 'utan Relativt Cookie Consent visas inställningen inte i byggaren', null === xf_settings_field( 'field_xf_cookie_consent' ) );

/*
 * Regression 1.1.0: för snabbt inskick fick tidigare FEJKAD SUCCÉ – besökaren
 * såg "Tack!" men ingenting skickades och ingenting sparades. Med autofyll
 * var en riktig besökare lätt så snabb, och leadet försvann spårlöst. Nu ska
 * spärren svara med ett mjukt fel som JS tyst gör om – aldrig svälja data.
 */
$GLOBALS['__mail']  = [];
$GLOBALS['__posts'] = [];
$fast_ts = time() - 1;
$res     = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'ts' => $fast_ts, 'sig' => call( $engine, 'sign', [ '12|' . $fast_ts ] ) ] ) ) );
check( 'för snabbt inskick får ett FEL, ingen fejkad succé', 425 === $res->status && false === ( $res->data['ok'] ?? true ) );
check( 'felet bär koden toofast och en väntetid', 'toofast' === ( $res->data['code'] ?? '' ) && ( $res->data['retry_after'] ?? 0 ) >= 1 );
check( 'ingenting sparas och inget mail går ut', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );

// Honungsfällan ska däremot FORTFARANDE luras – en bot ska tro att det gick bra.
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'xf_website' => 'https://spam.example' ] ) ) );
check( 'honungsfällan får fejkad succé', 200 === $res->status && true === ( $res->data['ok'] ?? false ) );
check( 'men ingenting sparas och inget mail går ut', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'sig' => 'fejkad' ] ) ) );
check( 'förfalskad signatur avvisas', 400 === $res->status );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'nonce' => 'fel' ] ) ) );
check( 'ogiltig nonce svarar 403 med kod så JS kan hämta ny och göra om', 403 === $res->status && 'nonce' === ( $res->data['code'] ?? '' ) );

$GLOBALS['__transients'][ 'xf_rl_' . md5( '203.0.113.9' ) ] = 5;
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'frekvensspärren svarar 429', 429 === $res->status && 'rate' === ( $res->data['code'] ?? '' ) );
$GLOBALS['__transients'] = [];

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'jagar' => 'foretag' ] ] ) ) );
check( 'valideringsfel svarar 422 per fält', 422 === $res->status && isset( $res->data['errors']['namn'], $res->data['errors']['epost'] ) );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'form' => 999 ] ) ) );
check( 'okänt formulär svarar 404', 404 === $res->status );

/*
 * 1.12.1: bara PUBLICERADE formulär tar emot token och inskick. Post-id:n är
 * heltal, så annars kan vem som helst fylla ett ofärdigt formulärs inkorg
 * och skicka mail till dess mottagare.
 */
foreach ( [ 'draft', 'pending', 'private', 'trash', 'future' ] as $status ) {
	$GLOBALS['__post_status'][12] = $status;
	$GLOBALS['__mail']            = [];
	$GLOBALS['__posts']           = [];
	$GLOBALS['__transients']      = [];
	$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
	check( "inskick till ett formulär med status {$status} svarar 404", 404 === $res->status && false === ( $res->data['ok'] ?? true ) );
	check( "…och ingenting sparas eller mailas ({$status})", [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );
	$tok = $engine->rest_token( new WP_REST_Request( [ 'form' => 12 ] ) );
	check( "token för ett formulär med status {$status} svarar 404", $tok instanceof WP_Error && 404 === ( $tok->data['status'] ?? 0 ) );
}
$GLOBALS['__post_status'] = [];
$GLOBALS['__transients']  = [];
$tok_res = $engine->rest_token( new WP_REST_Request( [ 'form' => 12 ] ) );
$tok     = $tok_res instanceof WP_REST_Response ? $tok_res->data : null;
check( 'ett publicerat formulär får fortfarande token', is_array( $tok ) && isset( $tok['nonce'], $tok['ts'], $tok['sig'] ) );

/*
 * Token-svaret får inte cachas av en sidcache eller CDN. Cachas det serveras
 * samma nonce till alla utloggade tills den går ut, och då avvisas varje
 * inskick med "Sessionen har gått ut" – även efter JS:ens omförsök, som får
 * samma gamla svar. Inloggade märker inget (cacheprogram går förbi dem).
 */
$tok_headers = $tok_res instanceof WP_REST_Response ? $tok_res->get_headers() : [];
check( 'token-svaret skickar Cache-Control: no-store', str_contains( (string) ( $tok_headers['Cache-Control'] ?? '' ), 'no-store' ) );
check( '…och no-cache, must-revalidate, max-age=0', str_contains( (string) ( $tok_headers['Cache-Control'] ?? '' ), 'no-cache' ) && str_contains( (string) ( $tok_headers['Cache-Control'] ?? '' ), 'must-revalidate' ) && str_contains( (string) ( $tok_headers['Cache-Control'] ?? '' ), 'max-age=0' ) );
check( '…Pragma: no-cache och ett utgånget Expires', 'no-cache' === ( $tok_headers['Pragma'] ?? '' ) && '' !== ( $tok_headers['Expires'] ?? '' ) );
check( '…och LiteSpeeds egen header X-LiteSpeed-Cache-Control: no-cache', 'no-cache' === ( $tok_headers['X-LiteSpeed-Cache-Control'] ?? '' ) );
check( 'sidcacher som läser DONOTCACHEPAGE går förbi token-svaret', defined( 'DONOTCACHEPAGE' ) && true === DONOTCACHEPAGE );

$nocache_calls = [];
add_action( 'litespeed_control_set_nocache', static function ( $why = '' ) use ( &$nocache_calls ) {
	$nocache_calls[] = $why;
} );
$engine->rest_token( new WP_REST_Request( [ 'form' => 12 ] ) );
check( 'LiteSpeed Cache får veta att token-svaret inte ska cachas (litespeed_control_set_nocache)', 1 === count( $nocache_calls ) );

// Varje token är ny: ts följer klockan, och svaret är signerat för formuläret.
check( 'token-svarets ts är aktuellt (inte en cachad kopia)', abs( time() - (int) ( $tok['ts'] ?? 0 ) ) <= 2 );

// Ett fel (okänt formulär) cachas inte heller som ett lyckat svar.
$missing = $engine->rest_token( new WP_REST_Request( [ 'form' => 999999 ] ) );
check( 'okänt formulär ger fortfarande 404, inte ett token-svar', $missing instanceof WP_Error );
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'och tar fortfarande emot inskick', 200 === $res->status && true === ( $res->data['ok'] ?? false ) );
$GLOBALS['__transients'] = [];

// Shortcoden ritar inte ut ett formulär som inte kan ta emot något.
$GLOBALS['__post_status'][12] = 'draft';
check( 'shortcoden ritar inte ut ett utkast för besökare', '' === $engine->render_shortcode( [ 'id' => 12 ] ) );
$GLOBALS['__post_status'] = [];
check( 'men ritar ut det publicerade', str_contains( $engine->render_shortcode( [ 'id' => 12 ] ), '<form' ) );

echo "\nTack-sida\n";

/** Plockar ut ett fält ur inställningsgruppen. */
function xf_settings_field( string $key ): ?array {
	foreach ( $GLOBALS['__field_groups']['group_xf_settings']['fields'] ?? [] as $field ) {
		if ( ( $field['key'] ?? '' ) === $key ) {
			return $field;
		}
	}
	return null;
}

check( 'fältet Tack-sida finns i inställningarna', null !== xf_settings_field( 'field_xf_redirect' ) );

$GLOBALS['__form']['xf_redirect'] = '/tack/';
$GLOBALS['__transients'] = [];

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'tack-sidan följer med i svaret vid lyckat inskick', ( $res->data['redirect'] ?? '' ) === '/tack/' );

// Honungsfällans fejkade succé ska vara omöjlig att skilja från ett riktigt svar.
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'xf_website' => 'spam' ] ) ) );
check( 'fejkade succén bär samma tack-sida', ( $res->data['redirect'] ?? '' ) === '/tack/' );

check(
	'tack-sidan är med i exportens vitlista',
	array_key_exists( 'xf_redirect', Relativt_Form_Portability::instance()->build_payload( 12 )['settings'] )
);

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nDolda fält\n";

/*
 * Regression 1.1.3. Fälttypen Dolt fält renderades och fick sitt värde från
 * shortcode-attributet – men JS skickade aldrig med det, eftersom nyttolasten
 * hoppade över alla fält med dold wrapper (skyddet för villkorsdolda fält
 * träffade även typen Dolt fält). Serverledet testas här; webbläsarledet i
 * form.spec.js.
 */
$with_hidden = $engine->validate( 12, $base + [ 'audit' => 'Webb' ] );
check( 'dolt fälts värde valideras och följer med', value_of( $with_hidden['values'], 'audit' ) === 'Webb' );

$GLOBALS['__form']['xf_subject'] = 'Ny audit-förfrågan – {audit}';
[ , $audit_subject ] = call( $engine, 'resolve_recipient', [ 12, $with_hidden['values'] ] );
check( 'och kan användas i ämnesraden', 'Ny audit-förfrågan – Webb' === $audit_subject, $audit_subject );
$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

$without = $engine->validate( 12, $base );
check( 'tomt dolt fält ger tomt värde, inget fel', ! isset( $without['errors']['audit'] ) && '' === value_of( $without['values'], 'audit' ) );

echo "\nExport och import\n";

$port    = Relativt_Form_Portability::instance();
$payload = $port->build_payload( 12 );

check( 'exporten märks som en formulärexport', ( $payload['_type'] ?? '' ) === 'relativt-formular' );
check( 'schemaversion följer med', ( $payload['_schema'] ?? 0 ) === Relativt_Form_Portability::SCHEMA );
check( 'titeln följer med', ( $payload['title'] ?? '' ) === 'Kontaktformulär' );
check( 'fälten följer med', count( $payload['settings']['xf_fields'] ?? [] ) === 9 );
check( 'mottagarreglerna följer med', count( $payload['settings']['xf_rules'] ?? [] ) === 1 );
check( 'mottagaradressen följer med', ( $payload['settings']['xf_to'] ?? '' ) === 'info@exempel.se' );
check( 'hjälptexten följer med', ( $payload['settings']['xf_fields'][7]['help'] ?? '' ) === 'Berätta gärna kort vad det gäller.' );

/*
 * Inskicken är personuppgifter och får ALDRIG följa med en definitionsexport
 * som skickas mellan sajter. De hör hemma i CSV-exporten, bakom en egen nonce.
 */
check( 'inga inskick läcker med i exporten', ! str_contains( strtolower( wp_json_encode( $payload ) ), 'entry' ) );

// Vitlistan: en riggad fil ska inte kunna skriva vad som helst.
$clean = new ReflectionMethod( Relativt_Form_Portability::class, 'clean' );
xf_accessible( $clean );

check( 'okänd fälttyp faller tillbaka på text', $clean->invoke( $port, 'javascript', 'type' ) === 'text' );
check( 'känd fälttyp släpps igenom', $clean->invoke( $port, 'textarea', 'type' ) === 'textarea' );
check( 'okänd bredd faller tillbaka på full', $clean->invoke( $port, '"><script>', 'width' ) === 'full' );
check( 'tredjedelsbredd släpps igenom vid import', $clean->invoke( $port, 'third', 'width' ) === 'third' );
check( 'halv bredd släpps fortfarande igenom', $clean->invoke( $port, 'half', 'width' ) === 'half' );
check( 'nycklar saneras', $clean->invoke( $port, 'Jag Är!', 'key' ) === 'jagr' );
check( 'kvarhållning kan inte bli negativ', $clean->invoke( $port, -50, 'int' ) === 0 );
check( 'skript stryps ur samtyckestexten', ! str_contains( (string) $clean->invoke( $port, '<p>Hej</p><script>fetch(1)</script>', 'html' ), '<script' ) );

$rows = new ReflectionMethod( Relativt_Form_Portability::class, 'clean_rows' );
xf_accessible( $rows );
$smuggled = $rows->invoke( $port, [ [ 'label' => 'Namn', 'type' => 'text', 'skadlig_kolumn' => 'x' ] ], [ 'label' => 'text', 'type' => 'type' ] );

check( 'okända kolumner kastas vid import', ! array_key_exists( 'skadlig_kolumn', $smuggled[0] ) );
check( 'och de vitlistade behålls', ( $smuggled[0]['label'] ?? '' ) === 'Namn' );

echo "\nStandardvärden\n";

check( 'okänt namn ger tom sträng', Relativt_Form_Settings::get( 'hittepa' ) === '' );
check( 'kända namn finns i listan', Relativt_Form_Settings::get( 'xf_from_name' ) === '' );

echo "\nFormulärdefinitionen (headless)\n";

/*
 * GET /form/<id> är publikt och cachas av frontend. Det som får synas är
 * fälten och besökartexterna – aldrig vart inskicken går eller hur de sparas.
 */
$GLOBALS['__routes'] = [];
$engine->register_routes();
$form_route = $GLOBALS['__routes']['relativt-form/v1/form/(?P<id>\d+)'] ?? null;

check( 'definitionsrutten registreras', null !== $form_route );
check( 'och är en publik GET', 'GET' === ( $form_route['methods'] ?? '' ) && '__return_true' === ( $form_route['permission_callback'] ?? '' ) );
check( 'id tas emot som heltal', 'integer' === ( $form_route['args']['id']['type'] ?? '' ) );
check( 'token- och submit-rutterna är oförändrat publika',
	'__return_true' === ( $GLOBALS['__routes']['relativt-form/v1/token']['permission_callback'] ?? '' )
	&& '__return_true' === ( $GLOBALS['__routes']['relativt-form/v1/submit']['permission_callback'] ?? '' ) );

Relativt_Form::flush_fields_cache();
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );

check( 'publicerat formulär svarar med en definition', is_array( $def ) && 12 === ( $def['id'] ?? 0 ) );
check( 'titeln följer med', 'Kontaktformulär' === ( $def['title'] ?? '' ) );
// 1.6.0: statistikvalet är en admininställning och tas bort ur den publika definitionen.
// 1.8.0: autocomplete skickas som färdigt värde för attributet.
$public_expected = array_map( static function ( $f ) use ( $engine ) { unset( $f['stats'] ); $f['autocomplete'] = $engine->autocomplete_for( $f ); return $f; }, $engine->get_fields( 12 ) );
check( 'fälten är get_fields() utan statistikvalet och med upplöst autocomplete, oförändrade i JSON', json_decode( wp_json_encode( $def['fields'] ?? null ), true ) === json_decode( wp_json_encode( $public_expected ), true ) );
check( 'statistikvalet följer aldrig med i den publika definitionen', ! str_contains( (string) wp_json_encode( $def['fields'] ?? null ), '"stats"' ) );
check( 'choices är alltid ett objekt i JSON, även tomt', str_contains( wp_json_encode( $def['fields'], JSON_UNESCAPED_UNICODE ), '"key":"namn","label":"Namn","show_label":true,"placeholder":"För- och efternamn","help":"","choices":{}' ) );
check( 'och värde => etikett behålls', '{"foretag":"Företag","kandidat":"Kandidat"}' === wp_json_encode( $def['fields'][0]['choices'] ?? null, JSON_UNESCAPED_UNICODE ) );
check( 'knapptexterna följer med', 'Skicka' === ( $def['texts']['submit'] ?? '' ) && 'Skickar…' === ( $def['texts']['sending'] ?? '' ) );
check( 'tacktexterna följer med', 'Tack för ditt meddelande!' === ( $def['texts']['thanks_title'] ?? '' ) && 'Vi återkommer till dig så snart vi kan.' === ( $def['texts']['thanks_text'] ?? '' ) );
check( 'samtyckestexten följer med som html', str_contains( (string) ( $def['texts']['consent'] ?? '' ), '<a href="/integritetspolicy/">' ) );
check( 'samtyckesrutan är ett boolvärde', false === ( $def['texts']['consent_box'] ?? null ) );
check( 'utan tack-sida är redirect tom', '' === ( $def['texts']['redirect'] ?? null ) );
check( 'felmeddelandet följer med', 'Något gick fel. Försök igen, eller mejla oss direkt.' === ( $def['texts']['error'] ?? '' ) );
check( 'honungsfältets namn följer med', 'xf_website' === ( $def['honeypot'] ?? '' ) );
check( 'REST-roten följer med', '/__mock__/relativt-form/v1/' === ( $def['rest'] ?? '' ) );
check( 'meddelandena följer med', $engine->messages() === ( $def['messages'] ?? null ) );
check( 'Turnstile är av som standard', [ 'enabled' => false, 'site_key' => '' ] === ( $def['turnstile'] ?? null ) );

// Fallback-kedjan: formulärets värde → Standardvärden → kodens fallback.
unset( $GLOBALS['__form']['xf_thanks_title'], $GLOBALS['__form']['xf_submit_text'] );
$GLOBALS['__options']['relativt_form_defaults'] = [ 'xf_thanks_title' => 'Tack från standardvärdena' ];
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'tomt formulärvärde ärver Standardvärden', 'Tack från standardvärdena' === ( $def['texts']['thanks_title'] ?? '' ) );
check( 'och utan standardvärde gäller kodens fallback', 'Skicka' === ( $def['texts']['submit'] ?? '' ) );
unset( $GLOBALS['__options']['relativt_form_defaults'] );
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'tack-rubrikens fallback är densamma som renderarens', 'Tack!' === ( $def['texts']['thanks_title'] ?? '' ) );
$GLOBALS['__form'] = xf_test_form();

$GLOBALS['__form']['xf_redirect'] = '/tack/';
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'tack-sidan följer med', '/tack/' === ( $def['texts']['redirect'] ?? '' ) );
$GLOBALS['__form'] = xf_test_form();

// Rubriker behövs för layouten i frontend.
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'heading', 'key' => '', 'label' => 'Om dig' ];
Relativt_Form::flush_fields_cache();
$def   = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
$types = array_column( json_decode( wp_json_encode( $def['fields'] ?? [] ), true ), 'type' );
check( 'fält av typen Rubrik följer med', in_array( 'heading', $types, true ) );
$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

// En engelsk sajt filtrerar texterna – klienten ska få samma som serverns 422.
add_filter( 'relativt_form_messages', static fn( $m ) => array_merge( $m, [ 'required' => 'This field is required.', 'turnstile' => 'Please wait for the check.' ] ) );
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'meddelandena följer med EFTER filtret', 'This field is required.' === ( $def['messages']['required'] ?? '' ) );
check( 'den nya nyckeln turnstile kan filtreras', 'Please wait for the check.' === ( $engine->messages()['turnstile'] ?? '' ) );
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'jagar' => 'foretag' ] ] ) ) );
check( 'och serverns 422 säger samma sak', 'This field is required.' === ( $res->data['errors']['namn'] ?? '' ) );
remove_all_filters( 'relativt_form_messages' );
$GLOBALS['__transients'] = [];

check( 'turnstile har en svensk standardtext', str_contains( $engine->messages()['turnstile'] ?? '', 'Säkerhetskontrollen' ) );

$GLOBALS['__post_status'][12] = 'draft';
$res = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'utkast svarar 404', $res instanceof WP_Error && 404 === ( $res->data['status'] ?? 0 ) );
$GLOBALS['__post_status'][12] = 'private';
$res = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'privat formulär svarar 404', $res instanceof WP_Error && 404 === ( $res->data['status'] ?? 0 ) );
$GLOBALS['__post_status'] = [];
$res = $engine->rest_form( new WP_REST_Request( [ 'id' => 999 ] ) );
check( 'okänt formulär svarar 404', $res instanceof WP_Error && 404 === ( $res->data['status'] ?? 0 ) );

/*
 * Läckagetestet. Slår på Turnstile med nycklar så att även secret finns i
 * omlopp, serialiserar hela svaret och letar efter både nycklarnas NAMN och
 * deras VÄRDEN – ett namnbyte i koden ska inte kunna smita förbi.
 */
$GLOBALS['__form']['xf_turnstile']               = 1;
$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => 'hemlig-secret-123' ];
$def  = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
$json = (string) wp_json_encode( $def, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
$form = xf_test_form();

$leaks = [];
foreach ( [ 'xf_to', 'xf_rules', 'xf_from_name', 'xf_from_email', 'xf_subject', 'xf_store', 'xf_retention', 'xf_log_ip', 'secret' ] as $needle ) {
	if ( str_contains( $json, $needle ) ) {
		$leaks[] = $needle;
	}
}
foreach ( [ $form['xf_to'], $form['xf_from_email'], $form['xf_subject'], $form['xf_rules'][0]['email'], $form['xf_rules'][0]['subject'], 'hemlig-secret-123' ] as $needle ) {
	if ( str_contains( $json, (string) $needle ) ) {
		$leaks[] = $needle;
	}
}
check( 'inga mottagare, avsändare, ämnen, lagringsval eller nycklar läcker', [] === $leaks, implode( ', ', $leaks ) );
check( 'aktiv Turnstile syns med site key', [ 'enabled' => true, 'site_key' => '1x00000000000000000000AA' ] === ( $def['turnstile'] ?? null ) );

$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => '' ];
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'utan secret är Turnstile avstängt i definitionen', [ 'enabled' => false, 'site_key' => '' ] === ( $def['turnstile'] ?? null ) );
$GLOBALS['__form']    = xf_test_form();
$GLOBALS['__options'] = [];

echo "\nTurnstile: inställningar\n";

$settings_group = $GLOBALS['__field_groups']['group_xf_settings']['fields'] ?? [];
$ts_field       = null;
foreach ( $settings_group as $f ) {
	if ( 'field_xf_turnstile' === ( $f['key'] ?? '' ) ) {
		$ts_field = $f;
	}
}
check( 'formuläret har kryssrutan Kräv Turnstile', 'xf_turnstile' === ( $ts_field['name'] ?? '' ) && 'true_false' === ( $ts_field['type'] ?? '' ) );
check( 'och den är av som standard', 0 === ( $ts_field['default_value'] ?? null ) );
check( 'den ligger under fliken Skydd', in_array( 'Skydd', array_column( $settings_group, 'label' ), true ) );

$settings = Relativt_Form_Settings::instance();
$settings->register();
check( 'nycklarna registreras som eget alternativ', isset( $GLOBALS['__settings']['relativt_form_turnstile'] ) );
check( 'skilt från standardvärdena', '' === Relativt_Form_Settings::get( 'secret' ) && '' === Relativt_Form_Settings::get( 'site_key' ) );

$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => 'db-site', 'secret' => 'db-secret' ];
$keys = Relativt_Form_Settings::turnstile_keys();
check( 'nycklarna läses ur databasen', 'db-site' === $keys['site_key'] && 'db-secret' === $keys['secret'] && ! $keys['secret_const'] );

check( 'tomt secret-fält vid sparning behåller den sparade', [ 'site_key' => 'ny-site', 'secret' => 'db-secret' ] === $settings->sanitize_turnstile( [ 'site_key' => 'ny-site', 'secret' => '' ] ) );
check( 'ny secret ersätter den gamla', 'ny-secret' === $settings->sanitize_turnstile( [ 'site_key' => 'db-site', 'secret' => ' ny-secret ' ] )['secret'] );
check( 'krysset Ta bort rensar secret', '' === $settings->sanitize_turnstile( [ 'site_key' => 'db-site', 'secret' => '', 'secret_clear' => '1' ] )['secret'] );
check( 'saknas alternativet i POST behålls allt', [ 'site_key' => 'db-site', 'secret' => 'db-secret' ] === $settings->sanitize_turnstile( null ) );
check( 'site key saneras', 'abc' === $settings->sanitize_turnstile( [ 'site_key' => '<b>abc</b>' ] )['site_key'] );

ob_start();
$settings->render();
$page = (string) ob_get_clean();
check( 'inställningssidan visar Turnstile-fälten', str_contains( $page, 'Turnstile site key' ) && str_contains( $page, 'Turnstile secret key' ) );
check( 'secret renderas aldrig i HTML', ! str_contains( $page, 'db-secret' ) );
check( 'men det syns att en secret är sparad', str_contains( $page, 'Sparad – lämna tomt för att behålla' ) );
$GLOBALS['__options'] = [];

/*
 * Konstanterna går inte att avdefiniera, så de prövas i en egen PHP-process
 * med samma rigg. Databasen har andra värden – konstanterna ska vinna, och
 * konstantens secret får inte heller hamna i HTML:en.
 */
$probe = <<<'PHP'
define( 'RELATIVT_FORM_TURNSTILE_SITE_KEY', 'konst-site' );
define( 'RELATIVT_FORM_TURNSTILE_SECRET', 'konst-secret' );
require getenv( 'XF_HARNESS' );
$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => 'db-site', 'secret' => 'db-secret' ];
ob_start();
Relativt_Form_Settings::instance()->render();
$page = ob_get_clean();
echo json_encode( [ 'keys' => Relativt_Form_Settings::turnstile_keys(), 'leak' => str_contains( $page, 'konst-secret' ) || str_contains( $page, 'db-secret' ), 'note' => str_contains( $page, 'Satt i wp-config.php' ) ] );
PHP;
$cmd = escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg( $probe );
$out = shell_exec( 'XF_HARNESS=' . escapeshellarg( __DIR__ . '/harness.php' ) . ' ' . $cmd );
$probe_result = json_decode( (string) $out, true );
check( 'konstanterna vinner över databasen',
	'konst-site' === ( $probe_result['keys']['site_key'] ?? '' ) && 'konst-secret' === ( $probe_result['keys']['secret'] ?? '' ),
	(string) $out );
check( 'inställningssidan säger att värdet kommer från wp-config.php', true === ( $probe_result['note'] ?? false ) );
check( 'och skriver varken konstantens eller databasens secret', false === ( $probe_result['leak'] ?? true ) );

check( 'avinstallationen rensar nycklarna', str_contains( (string) file_get_contents( __DIR__ . '/../uninstall.php' ), "delete_option( 'relativt_form_turnstile' )" ) );

$GLOBALS['__form']['xf_turnstile'] = 1;
$payload = $port->build_payload( 12 );
check( 'Kräv Turnstile följer med i exporten', 1 === ( $payload['settings']['xf_turnstile'] ?? null ) );
check( 'och importen tar emot det som bool', 1 === $clean->invoke( $port, 'ja', 'bool' ) );
$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => 'db-site', 'secret' => 'db-secret' ];
check( 'nycklarna följer aldrig med i exporten', ! str_contains( (string) wp_json_encode( $port->build_payload( 12 ) ), 'db-s' ) );
$GLOBALS['__form']    = xf_test_form();
$GLOBALS['__options'] = [];

echo "\nTurnstile: rendering\n";

$render = $ref->getMethod( 'render_form' );
xf_accessible( $render );

$GLOBALS['__assets'] = [];
$plain = $render->invoke( $engine, 12, [], '' );
check( 'av som standard: ingen widget', ! str_contains( $plain, 'cf-turnstile' ) );
check( 'och inget skript från Cloudflare', ! isset( $GLOBALS['__assets']['enq:script:relativt-formular-turnstile'] ) );

$GLOBALS['__form']['xf_turnstile'] = 1;
$missing = $render->invoke( $engine, 12, [], '' );
check( 'påslaget utan nycklar: ingen widget, formuläret fungerar som förut', ! str_contains( $missing, 'cf-turnstile' ) && str_contains( $missing, 'xf-submit' ) );

$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => 'hemlig' ];
$with = $render->invoke( $engine, 12, [], '' );
check( 'påslaget med nycklar: widgeten renderas', str_contains( $with, 'class="xf-turnstile cf-turnstile" data-sitekey="1x00000000000000000000AA" data-xf-turnstile' ) );
check( 'ovanför knappen', strpos( $with, 'data-xf-turnstile' ) < strpos( $with, 'class="xf-actions"' ) );
check( 'med en egen felrad', str_contains( $with, 'data-xf-error="turnstile"' ) );
check( 'secret syns inte i markupen', ! str_contains( $with, 'hemlig' ) );
check( 'Cloudflares skript köas', isset( $GLOBALS['__assets']['enq:script:relativt-formular-turnstile'] ) );

$tag = $engine->turnstile_script_tag( "<script src='https://challenges.cloudflare.com/turnstile/v0/api.js' id='relativt-formular-turnstile-js'></script>", 'relativt-formular-turnstile' );
check( 'skriptet laddas async defer', str_contains( $tag, ' async defer src=' ) );
check( 'andra skript rörs inte', "<script src='x.js'></script>" === $engine->turnstile_script_tag( "<script src='x.js'></script>", 'relativt-formular' ) );
$GLOBALS['__form']    = xf_test_form();
$GLOBALS['__options'] = [];
$GLOBALS['__assets']  = [];

echo "\nTurnstile: inskick\n";

$GLOBALS['__transients'] = [];
$GLOBALS['__mail']       = [];
$GLOBALS['__posts']      = [];
$_SERVER['REMOTE_ADDR']  = '203.0.113.9';

/**
 * Nollställer räknarna mellan fallen.
 *
 * @param array|WP_Error $remote Siteverify-svaret som riggen ska ge.
 */
function xf_ts_reset( $remote = [ 'code' => 200, 'body' => '{"success":true}' ] ): void {
	$GLOBALS['__transients']   = [];
	$GLOBALS['__mail']         = [];
	$GLOBALS['__posts']        = [];
	$GLOBALS['__remote']       = $remote;
	$GLOBALS['__remote_calls'] = [];
}

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'av som standard: inskick utan token går igenom', 200 === $res->status );
check( 'och siteverify anropas aldrig', [] === $GLOBALS['__remote_calls'] );

xf_ts_reset();
$GLOBALS['__form']['xf_turnstile'] = 1;
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'påslaget utan nycklar blockerar inte', 200 === $res->status && [] === $GLOBALS['__remote_calls'] );

$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => 'hemlig' ];

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'påslaget utan token svarar 403 turnstile', 403 === $res->status && 'turnstile' === ( $res->data['code'] ?? '' ) );
check( 'med meddelandet ur messages()', $engine->messages()['turnstile'] === ( $res->data['message'] ?? '' ) );
check( 'en tom token frågar inte Cloudflare', [] === $GLOBALS['__remote_calls'] );
check( 'ingenting sparas och inget mail går ut', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );

xf_ts_reset();
$res  = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
$call = $GLOBALS['__remote_calls'][0] ?? [];
check( 'giltig token går igenom', 200 === $res->status && true === ( $res->data['ok'] ?? false ) );
check( 'siteverify anropas en gång mot rätt adress', 1 === count( $GLOBALS['__remote_calls'] ) && 'https://challenges.cloudflare.com/turnstile/v0/siteverify' === ( $call['url'] ?? '' ) );
check( 'med secret, token och besökarens IP', [ 'secret' => 'hemlig', 'response' => 'giltig-token', 'remoteip' => '203.0.113.9' ] === ( $call['args']['body'] ?? null ) );
check( 'och 5 sekunders timeout', 5 === ( $call['args']['timeout'] ?? 0 ) );
check( 'inskicket sparas och mailas', 1 === count( $GLOBALS['__posts'] ) && 1 === count( $GLOBALS['__mail'] ) );

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'cf-turnstile-response' => 'giltig-token' ] ) ) );
check( 'widgetens eget fältnamn cf-turnstile-response tas också emot', 200 === $res->status && 'giltig-token' === ( $GLOBALS['__remote_calls'][0]['args']['body']['response'] ?? '' ) );

xf_ts_reset( [ 'code' => 200, 'body' => '{"success":false,"error-codes":["invalid-input-response"]}' ] );
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'fel-token' ] ) ) );
check( 'ogiltig token svarar 403 turnstile', 403 === $res->status && 'turnstile' === ( $res->data['code'] ?? '' ) );
check( 'och ingenting sparas', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );
check( 'en vanlig ogiltig token är ingen driftvarning', false === get_transient( 'relativt_form_turnstile_issue' ) );

add_filter( 'relativt_form_client_ip', static fn() => '198.51.100.7' );
xf_ts_reset();
$engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'remoteip går genom relativt_form_client_ip', '198.51.100.7' === ( $GLOBALS['__remote_calls'][0]['args']['body']['remoteip'] ?? '' ) );
remove_all_filters( 'relativt_form_client_ip' );

/*
 * Ordningen. En Turnstile-token kan bara verifieras en gång. Spärrarna som
 * JS tyst gör om efter (toofast, nonce) MÅSTE därför slå till innan
 * siteverify, annars bränns token och omsändningen faller på Turnstile.
 */
xf_ts_reset();
$fast_ts = time() - 1;
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token', 'ts' => $fast_ts, 'sig' => call( $engine, 'sign', [ '12|' . $fast_ts ] ) ] ) ) );
check( 'toofast svarar 425 …', 425 === $res->status && 'toofast' === ( $res->data['code'] ?? '' ) );
check( '… utan att anropa siteverify (token bränns inte)', [] === $GLOBALS['__remote_calls'] );

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token', 'nonce' => 'fel' ] ) ) );
check( 'utgången nonce anropar inte heller siteverify', 403 === $res->status && 'nonce' === ( $res->data['code'] ?? '' ) && [] === $GLOBALS['__remote_calls'] );

xf_ts_reset();
$GLOBALS['__transients'][ 'xf_rl_' . md5( '203.0.113.9' ) ] = 5;
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'frekvensspärren slår till före siteverify', 429 === $res->status && [] === $GLOBALS['__remote_calls'] );

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token', 'xf_website' => 'spam' ] ) ) );
check( 'honungsfällan slår till före siteverify', 200 === $res->status && [] === $GLOBALS['__remote_calls'] && [] === $GLOBALS['__posts'] );

xf_ts_reset();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token', 'fields' => [ 'jagar' => 'foretag' ] ] ) ) );
check( 'valideringen kommer efter Turnstile (token är förbrukad vid 422)', 422 === $res->status && 1 === count( $GLOBALS['__remote_calls'] ) );

/*
 * Fail open: Cloudflare går inte att nå. Inskicket ska gå igenom, felet
 * loggas och syns som admin-notis tills en verifiering lyckas igen.
 */
$log = tempnam( sys_get_temp_dir(), 'xf-log' );
$old_log = ini_set( 'error_log', $log );

xf_ts_reset( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ) );
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'siteverify nere: inskicket släpps igenom (fail open)', 200 === $res->status && 1 === count( $GLOBALS['__posts'] ) );
check( 'och felet loggas', str_contains( (string) file_get_contents( $log ), 'Turnstile siteverify kunde inte nås (cURL error 28' ) );
$issue = get_transient( 'relativt_form_turnstile_issue' );
check( 'och sparas för admin-notisen', 'unreachable' === ( $issue['kind'] ?? '' ) );

$GLOBALS['__remote'] = [ 'code' => 502, 'body' => '<html>Bad gateway</html>' ];
$GLOBALS['__posts']  = [];
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'svar som inte är JSON behandlas likadant', 200 === $res->status && str_contains( (string) file_get_contents( $log ), 'HTTP 502 utan giltigt JSON-svar' ) );

$GLOBALS['__remote'] = [ 'code' => 200, 'body' => '{"success":true}' ];
$GLOBALS['__transients'][ 'relativt_form_turnstile_issue' ] = [ 'kind' => 'unreachable', 'time' => time() ];
$engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'nästa lyckade verifiering tar bort varningen', false === get_transient( 'relativt_form_turnstile_issue' ) );

xf_ts_reset( [ 'code' => 200, 'body' => '{"success":false,"error-codes":["invalid-input-secret"]}' ] );
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'turnstile' => 'giltig-token' ] ) ) );
check( 'fel secret: Cloudflares uttryckliga nej gäller (403)', 403 === $res->status && 'turnstile' === ( $res->data['code'] ?? '' ) );
check( 'men felinställningen loggas och syns i admin', str_contains( (string) file_get_contents( $log ), 'avvisade Turnstile-secret' ) && 'secret' === ( get_transient( 'relativt_form_turnstile_issue' )['kind'] ?? '' ) );

ini_set( 'error_log', (string) $old_log );
@unlink( $log );

echo "\nTurnstile: admin-notiser\n";

$GLOBALS['__can'] = true;
$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => '' ];
$GLOBALS['__screen'] = (object) [ 'base' => 'post', 'post_type' => 'relativt_form' ];
$_GET['post'] = 12;
xf_ts_reset();

ob_start();
$engine->turnstile_notice();
$notice = (string) ob_get_clean();
check( 'formuläret varnar när en nyckel saknas', str_contains( $notice, 'Kräv Turnstile är påslaget, men secret key saknas' ) );
check( 'och säger att formuläret ändå skickas', str_contains( $notice, 'skickas utan Turnstile' ) );

$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => 'hemlig' ];
ob_start();
$engine->turnstile_notice();
check( 'ingen varning när allt är på plats', '' === (string) ob_get_clean() );

$GLOBALS['__screen'] = (object) [ 'base' => 'edit', 'post_type' => 'relativt_entry' ];
$GLOBALS['__transients']['relativt_form_turnstile_issue'] = [ 'kind' => 'unreachable', 'time' => time() ];
ob_start();
$engine->turnstile_notice();
check( 'driftvarningen syns i inskicksvyn', str_contains( (string) ob_get_clean(), 'Cloudflare Turnstile gick inte att nå' ) );

$GLOBALS['__screen'] = (object) [ 'base' => 'dashboard', 'post_type' => '' ];
ob_start();
$engine->turnstile_notice();
check( 'men inte på andra sidor i wp-admin', '' === (string) ob_get_clean() );

unset( $_GET['post'], $GLOBALS['__screen'] );
$GLOBALS['__can']     = false;
$GLOBALS['__form']    = xf_test_form();
$GLOBALS['__options'] = [];
xf_ts_reset();

echo "\nStatistik: uppstart\n";

/*
 * 1.5.1: statistikfilen läses bara in i wp-admin. Frontend-fallet är den här
 * processen (riggen laddas med is_admin() falskt). Admin-fallet provas i en
 * egen PHP-process, eftersom uppstarten bara kan köras en gång per process.
 */
check( 'statistikfilen läses inte in för besökare', ! class_exists( 'Relativt_Form_Stats', false ) );
$admin_boot = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -r ' . escapeshellarg(
	'$GLOBALS["__is_admin"] = true; require ' . var_export( __DIR__ . '/harness.php', true ) . ';'
	. ' $s = class_exists( "Relativt_Form_Stats", false ) ? Relativt_Form_Stats::instance() : null;'
	. ' echo $s && in_array( [ $s, "add_page" ], array_column( $GLOBALS["__hooks"], "callback" ), true ) ? "startad" : "saknas";'
) );
check( 'men startas i wp-admin och hänger på admin_menu', 'startad' === trim( $admin_boot ), trim( $admin_boot ) );

// Resten av testerna kör klassen direkt.
require_once __DIR__ . '/../includes/class-relativt-form-stats.php';
$stats = Relativt_Form_Stats::instance();
check( 'och följer med i zip-filen', str_contains( (string) file_get_contents( __DIR__ . '/../build/build.php' ), "'includes/class-relativt-form-stats.php'" ) );

echo "\nStatistik: läsning av metafält\n";

$read_meta = new ReflectionMethod( Relativt_Form_Stats::class, 'read_meta' );
xf_accessible( $read_meta );
$arr_meta  = [ 'utm' => [ 'utm_source' => 'google' ], 'referrer' => 'https://exempel.se/' ];
check( 'en serialiserad array läses som array', $arr_meta === $read_meta->invoke( null, serialize( $arr_meta ) ) );
check( 'tom sträng ger tom sträng, inget fel', '' === $read_meta->invoke( null, '' ) );
check( 'en ickeserialiserad sträng lämnas orörd', 'bara text' === $read_meta->invoke( null, 'bara text' ) );

class Xf_Probe_Gadget {
	public static bool $woke = false;
	public function __wakeup(): void { self::$woke = true; }
	public function __destruct() { self::$woke = true; }
}
// Handskriven serialisering, så att testet inte själv skapar ett objekt.
$gadget  = 'O:15:"Xf_Probe_Gadget":0:{}';
$payload = $read_meta->invoke( null, $gadget );
check( 'objekt instansieras aldrig (allowed_classes)', ! ( $payload instanceof Xf_Probe_Gadget ) && ! Xf_Probe_Gadget::$woke );
$nested = $read_meta->invoke( null, 'a:1:{s:1:"x";' . $gadget . '}' );
check( 'ett objekt i en array blir heller ingen riktig instans', is_array( $nested ) && ! ( $nested['x'] instanceof Xf_Probe_Gadget ) && ! Xf_Probe_Gadget::$woke );
check( 'trasig serialisering ger false, inget fel', false === $read_meta->invoke( null, 'a:2:{s:1:"x";' ) );

echo "\nStatistik: kanaler\n";

$ch = static fn( array $utm = [], string $ref = '' ) => Relativt_Form_Stats::channel( [ 'utm' => $utm, 'referrer' => $ref ], 'exempel.se' );
check( 'gclid är betald sök', 'paid_search' === $ch( [ 'gclid' => 'abc' ] ) );
check( 'google / cpc är betald sök', 'paid_search' === $ch( [ 'utm_source' => 'google', 'utm_medium' => 'cpc' ] ) );
check( 'linkedin / paid_social är betald social', 'paid_social' === $ch( [ 'utm_source' => 'linkedin', 'utm_medium' => 'paid_social' ] ) );
check( 'linkedin / cpc är betald social, inte sök', 'paid_social' === $ch( [ 'utm_source' => 'LinkedIn', 'utm_medium' => 'CPC' ] ) );
check( 'display utan källa är övriga annonser', 'paid_other' === $ch( [ 'utm_source' => 'adform', 'utm_medium' => 'display' ] ) );
check( 'fbclid utan annonsparametrar är social', 'social' === $ch( [ 'fbclid' => 'xyz' ] ) );
check( 'utm_medium social är social', 'social' === $ch( [ 'utm_source' => 'nyhetsinlagg', 'utm_medium' => 'social' ] ) );
check( 'hänvisning från lnkd.in är social', 'social' === $ch( [], 'https://lnkd.in/abc' ) );
check( 'nyhetsbrev via utm_medium email', 'email' === $ch( [ 'utm_source' => 'kundbrev', 'utm_medium' => 'email' ] ) );
check( 'mailchimp som källa är e-post', 'email' === $ch( [ 'utm_source' => 'mailchimp' ] ) );
check( 'webbmail som hänvisare är e-post', 'email' === $ch( [], 'https://mail.google.com/' ) );
check( 'chatgpt.com som utm_source är AI', 'ai' === $ch( [ 'utm_source' => 'chatgpt.com' ] ) );
check( 'perplexity som hänvisare är AI', 'ai' === $ch( [], 'https://www.perplexity.ai/search?q=x' ) );
check( 'gemini.google.com är AI, inte sök', 'ai' === $ch( [], 'https://gemini.google.com/app' ) );
check( 'google.se som hänvisare är organisk sök', 'search' === $ch( [], 'https://www.google.se/' ) );
check( 'google.co.uk också', 'search' === $ch( [], 'https://www.google.co.uk/' ) );
check( 'bing som hänvisare är organisk sök', 'search' === $ch( [], 'https://www.bing.com/search?q=x' ) );
check( 'utm_medium organic är organisk sök', 'search' === $ch( [ 'utm_source' => 'google', 'utm_medium' => 'organic' ] ) );
check( 'okänd taggad kampanj är övriga kampanjer', 'campaign' === $ch( [ 'utm_source' => 'qr', 'utm_medium' => 'print' ] ) );
check( 'extern sida utan taggar är hänvisning', 'referral' === $ch( [], 'https://branschforum.se/artikel' ) );
check( 'den egna sajten som hänvisare räknas som direkt', 'direct' === $ch( [], 'https://www.exempel.se/om-oss/' ) );
check( 'ingenting alls är direkt', 'direct' === $ch() );
check( 'trasig metadata ger direkt i stället för fel', 'direct' === Relativt_Form_Stats::channel( [ 'utm' => 'trasig' ] ) );
check( 'facebook_ads / cpc är betald social', 'paid_social' === $ch( [ 'utm_source' => 'facebook_ads', 'utm_medium' => 'cpc' ] ) );
check( '"LinkedIn Ads" / cpc är betald social', 'paid_social' === $ch( [ 'utm_source' => 'LinkedIn Ads', 'utm_medium' => 'cpc' ] ) );
check( 'paidsearch utan avgränsare är betald sök', 'paid_search' === $ch( [ 'utm_source' => 'bing', 'utm_medium' => 'paidsearch' ] ) );
check( 'docs.google.com är hänvisning, inte sök', 'referral' === $ch( [], 'https://docs.google.com/document/d/1' ) );
check( 'sajtens egen underdomän är intern', 'direct' === $ch( [], 'https://shop.exempel.se/kassa' ) );
check( 'men en domän som bara slutar likadant är det inte', 'referral' === $ch( [], 'https://inteexempel.se/' ) );

add_filter( 'relativt_form_stats_channel', static fn( $c, $meta ) => 'nyhetsbrevet' === ( $meta['utm']['utm_source'] ?? '' ) ? 'email' : $c, 10, 2 );
check( 'filtret kan klassa om', 'email' === $ch( [ 'utm_source' => 'nyhetsbrevet' ] ) );
add_filter( 'relativt_form_stats_channel', static fn( $c ) => 'pahittad' );
check( 'en okänd kanal från filtret ignoreras', 'campaign' === $ch( [ 'utm_source' => 'qr' ] ) );
remove_all_filters( 'relativt_form_stats_channel' );

echo "\nStatistik: enhet, webbläsare och sidor\n";

$ua = [
	'iphone'  => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1',
	'android' => 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Mobile Safari/537.36',
	'tab'     => 'Mozilla/5.0 (Linux; Android 13; SM-X700) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36',
	'edge'    => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0 Safari/537.36 Edg/129.0',
	'mac'     => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_6) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15',
	'firefox' => 'Mozilla/5.0 (Windows NT 10.0; rv:131.0) Gecko/20100101 Firefox/131.0',
	'li'      => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 [LinkedInApp]/9.30',
];
check( 'iPhone är mobil', 'Mobil' === Relativt_Form_Stats::device( $ua['iphone'] ) );
check( 'Android-telefon är mobil', 'Mobil' === Relativt_Form_Stats::device( $ua['android'] ) );
check( 'Android utan Mobile är surfplatta', 'Surfplatta' === Relativt_Form_Stats::device( $ua['tab'] ) );
check( 'Windows är dator', 'Dator' === Relativt_Form_Stats::device( $ua['edge'] ) );
check( 'tom user agent är okänd', 'Okänd' === Relativt_Form_Stats::device( '' ) );
check( 'Edge känns igen före Chrome', 'Edge' === Relativt_Form_Stats::browser( $ua['edge'] ) );
check( 'Chrome', 'Chrome' === Relativt_Form_Stats::browser( $ua['android'] ) );
check( 'Safari', 'Safari' === Relativt_Form_Stats::browser( $ua['mac'] ) );
check( 'Firefox', 'Firefox' === Relativt_Form_Stats::browser( $ua['firefox'] ) );
check( 'LinkedIns appwebbläsare räknas för sig', 'LinkedIn-appen' === Relativt_Form_Stats::browser( $ua['li'] ) );

check( 'egen sida blir sökväg utan frågesträng', '/kontakt' === Relativt_Form_Stats::page_key( 'https://www.exempel.se/kontakt/?utm_source=x', 'exempel.se' ) );
check( 'startsidan blir /', '/' === Relativt_Form_Stats::page_key( 'https://exempel.se/', 'exempel.se' ) );
check( 'annan värd behåller värdnamnet', 'app.exempel.com/kontakt' === Relativt_Form_Stats::page_key( 'https://app.exempel.com/kontakt', 'exempel.se' ) );
check( 'tom url ger tom nyckel', '' === Relativt_Form_Stats::page_key( '', 'exempel.se' ) );

echo "\nStatistik: perioder\n";

$r30 = Relativt_Form_Stats::resolve_range( [], '2026-10-02' );
check( 'standard är senaste 30 dagarna', '30' === $r30['key'] && '2026-09-03' === $r30['from'] && '2026-10-02' === $r30['to'] && 30 === $r30['days'] );
check( 'jämförs med de 30 dagarna före', '2026-08-04' === $r30['prev_from'] && '2026-09-02' === $r30['prev_to'], $r30['prev_from'] . '–' . $r30['prev_to'] );
check( '30 dagar visas per dag', 'day' === $r30['granularity'] );
$r90 = Relativt_Form_Stats::resolve_range( [ 'period' => '90' ], '2026-10-02' );
check( '90 dagar visas per vecka', 'week' === $r90['granularity'] );
$ytd = Relativt_Form_Stats::resolve_range( [ 'period' => 'ytd' ], '2026-10-02' );
check( 'i år börjar 1 januari', '2026-01-01' === $ytd['from'] && 'month' === $ytd['granularity'] );
check( 'och jämförs med samma datum i fjol', '2025-01-01' === $ytd['prev_from'] && '2025-10-02' === $ytd['prev_to'] );
$custom = Relativt_Form_Stats::resolve_range( [ 'period' => 'custom', 'from' => '2026-09-30', 'to' => '2026-09-01' ], '2026-10-02' );
check( 'eget intervall åt fel håll vänds', '2026-09-01' === $custom['from'] && '2026-09-30' === $custom['to'] );
check( 'och får en läsbar etikett', '1 sep – 30 sep 2026' === $custom['label'], $custom['label'] );
$bad = Relativt_Form_Stats::resolve_range( [ 'period' => 'custom', 'from' => '2026-02-30', 'to' => 'igår' ], '2026-10-02' );
check( 'ogiltigt datum faller tillbaka till 30 dagar', '30' === $bad['key'] );
$fake = Relativt_Form_Stats::resolve_range( [ 'period' => '<script>' ], '2026-10-02' );
check( 'okänt periodval faller tillbaka till 30 dagar', '30' === $fake['key'] );
$all = Relativt_Form_Stats::resolve_range( [ 'period' => 'all' ], '2026-10-02', '2025-03-15' );
check( 'alla inskick börjar vid det äldsta', '2025-03-15' === $all['from'] && '' === $all['prev_from'] );

$weeks = Relativt_Form_Stats::buckets( '2026-09-01', '2026-09-30', 'week' );
check( 'veckostaplarna är ISO-veckor', array_keys( $weeks ) === [ '2026-W36', '2026-W37', '2026-W38', '2026-W39', '2026-W40' ], implode( ',', array_keys( $weeks ) ) );
check( 'och börjar på noll', 0 === array_sum( array_column( $weeks, 'count' ) ) );
check( 'dagstaplar har svensk etikett', '1 sep' === Relativt_Form_Stats::buckets( '2026-09-01', '2026-09-01', 'day' )['2026-09-01']['label'] );
check( 'årsskiftet hamnar i rätt ISO-vecka', '2026-W53' === Relativt_Form_Stats::bucket( '2027-01-01', 'week' ) );

$huge = Relativt_Form_Stats::resolve_range( [ 'period' => 'custom', 'from' => '1000-01-01', 'to' => '9999-12-31' ], '2026-10-02' );
check( 'orimligt intervall slutar i dag', '2026-10-02' === $huge['to'] );
check( 'och kapas till tio år', $huge['days'] <= 3653 && '2016-10-02' <= $huge['from'], $huge['from'] );
check( 'jämförelseperioden hamnar aldrig före år 0', (int) substr( $huge['prev_from'], 0, 4 ) > 1990, $huge['prev_from'] );
$future = Relativt_Form_Stats::resolve_range( [ 'period' => 'custom', 'from' => '2030-01-01', 'to' => '2030-02-01' ], '2026-10-02' );
check( 'intervall i framtiden krymper till i dag', '2026-10-02' === $future['from'] && '2026-10-02' === $future['to'] );
$old = Relativt_Form_Stats::resolve_range( [ 'period' => 'all' ], '2026-10-02', '1970-01-01' );
check( 'alla inskick börjar tidigast år 2000', '2016-10-02' <= $old['from'] && 'month' === $old['granularity'] );
$leap = Relativt_Form_Stats::resolve_range( [ 'period' => 'ytd' ], '2028-02-29' );
check( 'i år på skottdagen jämförs med 28 februari', '2027-02-28' === $leap['prev_to'], $leap['prev_to'] );
$prev_tz = date_default_timezone_get();
date_default_timezone_set( 'America/Santiago' );
check( 'en annan PHP-tidszon tappar ingen dag', 30 === count( Relativt_Form_Stats::buckets( '2026-09-01', '2026-09-30', 'day' ) ) );
date_default_timezone_set( $prev_tz );

$axis = Relativt_Form_Stats::column_chart( Relativt_Form_Stats::buckets( '2026-09-01', '2026-09-03', 'day' ) + [ 'x' => [ 'label' => 'x', 'title' => 'x', 'count' => 9, 'days' => 1, 'full' => 1 ] ], 'day' );
preg_match_all( '/text-anchor="end">([^<]+)</', $axis, $ticks );
check( 'axeln visar jämna heltal', [ '0', '3', '6', '9', '12' ] === $ticks[1], implode( ',', $ticks[1] ) );

echo "\nStatistik: sammanställning\n";

$rows = [
	[ 'date' => '2026-09-28 09:15:00', 'form' => 12, 'mail_ok' => '1', 'meta' => [ 'page' => 'https://exempel.se/kontakt/', 'landing' => 'https://exempel.se/tjanster/', 'referrer' => 'https://www.google.se/', 'ua' => $ua['edge'], 'utm' => [] ] ],
	[ 'date' => '2026-09-28 09:40:00', 'form' => 12, 'mail_ok' => '0', 'meta' => [ 'page' => 'https://exempel.se/kontakt/', 'landing' => 'https://exempel.se/kampanj/?utm_source=LinkedIn', 'referrer' => '', 'ua' => $ua['iphone'], 'utm' => [ 'utm_source' => 'LinkedIn', 'utm_medium' => 'paid_social', 'utm_campaign' => 'Höst26' ] ] ],
	[ 'date' => '2026-09-30 14:05:00', 'form' => 99, 'mail_ok' => '', 'meta' => [ 'page' => 'https://exempel.se/', 'landing' => 'https://exempel.se/', 'referrer' => 'https://exempel.se/om/', 'ua' => '', 'utm' => [ 'gclid' => 'abc' ] ] ],
	[ 'date' => '2026-10-01 23:59:00', 'form' => 12, 'mail_ok' => '1', 'meta' => 'trasig' ],
	[ 'date' => 'inget datum', 'form' => 12, 'meta' => [] ],
];
$range = Relativt_Form_Stats::resolve_range( [ 'period' => '7' ], '2026-10-02' );
$agg   = Relativt_Form_Stats::aggregate( $rows, $range, 'exempel.se' );
check( 'rader utan datum hoppas över', 4 === $agg['total'] );
check( 'staplarna räknas per dag', 2 === $agg['series']['2026-09-28']['count'] && 1 === $agg['series']['2026-10-01']['count'] && 0 === $agg['series']['2026-09-29']['count'] );
check( 'alla dagar i perioden finns med', 7 === count( $agg['series'] ) );
check( 'per formulär', [ '12' => 3, '99' => 1 ] === $agg['forms'] );
check( 'kanalerna räknas', 1 === ( $agg['channels']['search'] ?? 0 ) && 1 === ( $agg['channels']['paid_social'] ?? 0 ) && 1 === ( $agg['channels']['paid_search'] ?? 0 ) && 1 === ( $agg['channels']['direct'] ?? 0 ) );
check( 'utm-värden slås ihop oavsett versaler', [ 'linkedin' => 1 ] === $agg['utm_source'] && [ 'höst26' => 1 ] === $agg['utm_campaign'] );
check( 'kampanjdata räknar även klick-id', 2 === $agg['with_campaign'] );
check( 'UTM-taggade och bara klick-id räknas för sig', 1 === $agg['with_utm'] && 1 === $agg['click_only'] );
check( 'klick-id:na räknas per typ', [ 'gclid' => 1 ] === $agg['clicks'] );
check( 'egna sajten räknas inte som hänvisare', [ 'google.se' => 1 ] === $agg['referrers'] );
check( 'landningssidor grupperas utan frågesträng', 1 === ( $agg['landing']['/kampanj'] ?? 0 ) && 1 === ( $agg['landing']['/'] ?? 0 ) );
check( 'skickat från grupperas', 2 === ( $agg['pages']['/kontakt'] ?? 0 ) );
check( 'enheter räknas', 1 === ( $agg['devices']['Mobil'] ?? 0 ) && 1 === ( $agg['devices']['Dator'] ?? 0 ) && 2 === ( $agg['devices']['Okänd'] ?? 0 ) );
check( 'misslyckade mail räknas, tom status räknas inte', 1 === $agg['mail_failed'] );
check( 'veckodag och timme', 2 === ( $agg['heat'][1][9] ?? 0 ) && 1 === ( $agg['heat'][4][23] ?? 0 ) && 1 === ( $agg['heat'][3][14] ?? 0 ) );
check( 'topplistorna sorteras fallande', 12 === array_key_first( $agg['forms'] ) );

echo "\nStatistik: databas och cache\n";

$db = new Xf_Fake_Wpdb();
for ( $i = 1; $i <= 1203; $i++ ) {
	$db->entries[ 5000 + $i ] = [
		'date' => 0 === $i % 2 ? '2026-09-20 10:00:00' : '2026-09-05 16:30:00',
		'meta' => [
			'_xf_form_id' => 0 === $i % 4 ? 14 : 12,
			'_xf_mail_ok' => '1',
			'_xf_values'  => [ [ 'key' => 'epost', 'value' => 'hemlig@exempel.se' ] ],
			'_xf_email'   => 'hemlig@exempel.se',
			'_xf_meta'    => [ 'ip' => '203.0.113.9', 'ua' => $ua['iphone'], 'utm' => [ 'utm_source' => 0 === $i % 3 ? 'nyhetsbrev' : '' ] ],
		],
	];
}
// Utanför perioden – ska varken räknas eller läsas.
$db->entries[4000] = [ 'date' => '2026-08-01 12:00:00', 'meta' => [ '_xf_form_id' => 12, '_xf_meta' => [] ] ];
$db->entries[4001] = [ 'date' => '2026-08-20 12:00:00', 'meta' => [ '_xf_form_id' => 12, '_xf_meta' => [] ] ];
$GLOBALS['wpdb']         = $db;
$GLOBALS['__transients'] = [];

$rows_seen = iterator_to_array( call( $stats, 'rows', [ '2026-09-03', '2026-10-02', 0 ] ), false );
check( 'alla inskick i perioden läses över flera batcher', 1203 === count( $rows_seen ), (string) count( $rows_seen ) );
$batches = array_values( array_filter( $db->queries, static fn( $q ) => str_contains( $q, 'SELECT p.ID, p.post_date' ) ) );
check( 'i batcher om 500 med id som bokmärke, inte OFFSET', 3 === count( $batches ) && str_contains( $batches[1], 'p.ID > 5500' ) && ! str_contains( implode( ' ', $batches ), 'OFFSET' ) );
check( 'bara publicerade inskick i perioden', str_contains( $batches[0], "p.post_status = 'publish'" ) && str_contains( $batches[0], "p.post_date >= '2026-09-03 00:00:00' AND p.post_date <= '2026-10-02 23:59:59'" ) );
$metaq = array_values( array_filter( $db->queries, static fn( $q ) => str_contains( $q, 'post_id IN' ) ) );
check( 'metadatan hämtas med en fråga per batch', 3 === count( $metaq ) );
check( 'och bara de tre nycklar statistiken behöver', str_contains( $metaq[0], "meta_key IN ('_xf_form_id', '_xf_meta', '_xf_mail_ok')" ) );
check( 'serialiserad metadata packas upp', 'Mobil' === Relativt_Form_Stats::device( (string) ( $rows_seen[0]['meta']['ua'] ?? '' ) ) && 12 === $rows_seen[0]['form'] );
check( 'IP-adressen släpps vid inläsningen', ! array_key_exists( 'ip', $rows_seen[0]['meta'] ) );
check( 'fältvärden och e-post följer aldrig med', ! str_contains( serialize( $rows_seen ), 'hemlig@' ) );

$db->queries = [];
$rep = $stats->report( $r30, 0 );
check( 'rapporten räknar perioden', 1203 === $rep['total'] && 1203 === array_sum( array_column( $rep['series'], 'count' ) ) );
check( 'jämförelseperioden räknas med COUNT', 1 === $rep['prev'] && [] !== array_filter( $db->queries, static fn( $q ) => str_starts_with( $q, 'SELECT COUNT(*) FROM wp_posts p' ) ) );

$db->queries = [];
$again = $stats->report( $r30, 0 );
check( 'andra visningen kommer ur cachen', 1 === count( $db->queries ) && 1203 === $again['total'] );
check( 'fingeravtrycket frågar bara efter publicerade inskick', str_contains( $db->queries[0], "post_type = 'relativt_entry' AND post_status = 'publish'" ) );

$db->entries[9999] = [ 'date' => '2026-10-02 08:00:00', 'meta' => [ '_xf_form_id' => 12, '_xf_meta' => [] ] ];
check( 'ett nytt inskick bryter cachen direkt', 1204 === $stats->report( $r30, 0 )['total'] );
$db->mail_rev++;
$db->queries = [];
$stats->report( $r30, 0 );
check( 'mailstatus som skrivs efteråt bryter cachen', count( $db->queries ) > 1 );
unset( $db->entries[5001], $db->entries[5003] );
check( 'gallrade inskick bryter cachen', 1202 === $stats->report( $r30, 0 )['total'] );

$only = $stats->report( $r30, 14 );
$joined = array_filter( $db->queries, static fn( $q ) => str_contains( $q, "f.meta_key = '_xf_form_id' AND f.meta_value = '14'" ) );
check( 'formulärfiltret joinar på _xf_form_id', 300 === $only['total'] && [] !== $joined, (string) $only['total'] );
check( 'äldsta inskicket hittas för "alla"', '2026-08-01' === call( $stats, 'earliest', [ 0 ] ) );

echo "\nStatistik: sidan\n";

$rows[1]['meta']['utm']['utm_campaign'] = '<script>alert(1)</script>';
$rows[1]['meta']['referrer']            = 'https://<img src=x onerror=alert(1)>.se/';
$agg         = Relativt_Form_Stats::aggregate( $rows, $range, 'exempel.se' );
$agg['prev'] = 2;
$html        = $stats->render_report( $agg, $range, 0 );
check( 'nyckeltalen visas', str_contains( $html, 'xf-tile-value">4<' ) );
check( 'ökningen mot föregående period', str_contains( $html, '+100 %' ) && str_contains( $html, '▲' ) );
check( 'misslyckade mail länkar till filtrerad lista', str_contains( $html, 'xf_mail=failed' ) );
check( 'kanaler med svenska namn', str_contains( $html, 'Betald social' ) && str_contains( $html, 'Organisk sök' ) );
check( 'formulär som inte finns kvar namnges', str_contains( $html, 'Borttaget formulär (#99)' ) );
check( 'diagrammet har tabellvy', str_contains( $html, '<svg class="xf-chart"' ) && str_contains( $html, 'Visa som tabell' ) );
check( 'utm-värden escapas', ! str_contains( $html, '<script>alert' ) && str_contains( $html, '&lt;script&gt;' ) );
check( 'inga rå taggar från hänvisaren', ! str_contains( $html, '<img src=x' ) );
check( 'värmekartan har sju rader', 7 === substr_count( $html, '<tr><th scope="row">' ) );
check( 'kampanjraden delar upp UTM och klick-id', str_contains( $html, '2 av 4 inskick har kampanjdata – 1 med UTM-taggar och 1 med bara annonsklick-id (gclid/fbclid).' ) );
check( 'annonsklicken har ett eget kort', str_contains( $html, '<h3>Annonsklick</h3>' ) && str_contains( $html, 'Google Ads (gclid)' ) );

/*
 * 1.5.2: skärmdumpen som visade felet – 38 av 100 med kampanjdata men tre
 * tomma UTM-kort, eftersom alla 38 bara hade gclid/fbclid.
 */
$clicks_only = [
	[ 'date' => '2026-09-28 10:00:00', 'form' => 12, 'meta' => [ 'utm' => [ 'gclid' => 'abc' ] ] ],
	[ 'date' => '2026-09-29 10:00:00', 'form' => 12, 'meta' => [ 'utm' => [ 'fbclid' => 'xyz' ] ] ],
	[ 'date' => '2026-09-30 10:00:00', 'form' => 12, 'meta' => [ 'utm' => [] ] ],
];
$co         = Relativt_Form_Stats::aggregate( $clicks_only, $range, 'exempel.se' );
$co['prev'] = null;
$co_html    = $stats->render_report( $co, $range, 0 );
check( 'bara klick-id: raden säger det', str_contains( $co_html, '2 av 3 inskick har kampanjdata – 2 med bara annonsklick-id' ) && ! str_contains( $co_html, 'med UTM-taggar' ) );
check( 'och de tomma UTM-korten förklarar varför', 3 === substr_count( $co_html, 'Inga UTM-taggade inskick. 2 inskick har bara annonsklick-id' ) );
check( 'medan annonsklicken visas', str_contains( $co_html, 'Facebook/Instagram (fbclid)' ) );
$none = Relativt_Form_Stats::aggregate( [ $clicks_only[2] ], $range );
$none['prev'] = null;
$none_html    = $stats->render_report( $none, $range, 0 );
check( 'utan kampanjdata alls blir det vanliga tomtexten', str_contains( $none_html, 'Inget av 1 inskick har kampanjdata.' ) && str_contains( $none_html, 'Inga annonsklick under perioden.' ) && ! str_contains( $none_html, 'Inga UTM-taggade' ) );

/*
 * 1.6.1: listor där inte alla inskick har ett värde får en grå restrad, så
 * att andelarna går jämnt upp. Skärmdumpen: google.com 56 % och ingenting om
 * vart de andra 44 procenten tog vägen.
 */
$card_of = static function ( string $html, string $title ): string {
	return preg_match( '#<h3>' . preg_quote( esc_html( $title ), '#' ) . '</h3>(.*?)</section>#s', $html, $m ) ? $m[1] : '';
};
$shares = static fn( string $card ) => preg_match_all( '#<td class="num">([\d,]+) %</td>#', $card, $m ) ? array_sum( array_map( static fn( $v ) => (float) str_replace( ',', '.', $v ), $m[1] ) ) : 0;
$refcard = $card_of( $html, 'Hänvisande webbplatser' );
check( 'hänvisare: resten visas som egen rad', str_contains( $refcard, '<tr class="xf-muted"><td><span class="xf-label" title="Ingen extern webbplats">' ) && str_contains( $refcard, '<td class="num">2</td><td class="num">50 %</td>' ) ); // 2 av 4 har en extern hänvisare.
check( 'och förklaras', str_contains( $refcard, 'direkttrafik, okänd källa eller trafik från sajten själv' ) );
check( 'andelarna går jämnt upp i 100 %', 100.0 === (float) $shares( $refcard ), (string) $shares( $refcard ) );
check( 'utm_source får sin rest', str_contains( $card_of( $html, 'Kampanjkälla (utm_source)' ), '>Utan utm_source<' ) );
check( 'annonsklick får sin rest', str_contains( $card_of( $html, 'Annonsklick' ), '>Utan annonsklick<' ) );
check( 'listor som alltid täcker allt får ingen rest', ! str_contains( $card_of( $html, 'Kanaler' ), 'xf-muted' ) );

$many_refs = [];
for ( $i = 1; $i <= 14; $i++ ) {
	$many_refs[] = [ 'date' => '2026-09-30 10:00:00', 'form' => 12, 'meta' => [ 'referrer' => "https://sajt{$i}.se/" ] ];
}
$many_refs[] = [ 'date' => '2026-09-30 11:00:00', 'form' => 12, 'meta' => [] ];
$mr         = Relativt_Form_Stats::aggregate( $many_refs, $range, 'exempel.se' );
$mr['prev'] = null;
$mrcard     = $card_of( $stats->render_report( $mr, $range, 0 ), 'Hänvisande webbplatser' );
check( 'kapad lista behåller restraden sist', 10 === substr_count( $mrcard, '<tr' ) - 1 && str_contains( $mrcard, '>Ingen extern webbplats<' ) );
check( 'och räknar rätt i "Visar"', str_contains( $mrcard, 'Visar 9 av 14.' ) );
$nr         = Relativt_Form_Stats::aggregate( [ [ 'date' => '2026-09-30 10:00:00', 'form' => 12, 'meta' => [] ] ], $range );
$nr['prev'] = null;
check( 'inga hänvisare alls blir en rad på 100 %', str_contains( $card_of( $stats->render_report( $nr, $range, 0 ), 'Hänvisande webbplatser' ), '<td class="num">1</td><td class="num">100 %</td>' ) );

check( 'per formulär döljs när ett formulär är valt', ! str_contains( $stats->render_report( $agg, $range, 12 ), 'Per formulär' ) );

$empty = Relativt_Form_Stats::aggregate( [], $range );
$empty['prev'] = 0;
check( 'tom period säger det i klartext', str_contains( $stats->render_report( $empty, $range, 0 ), 'Inga sparade inskick under senaste 7 dagarna' ) );

$GLOBALS['__form']['xf_store']     = 0;
$coverage = call( $stats, 'coverage_notice', [ $r30, 0, [ new WP_Post( 12, 'Offert' ) ], '2026-10-02' ] );
check( 'formulär som inte sparar inskick pekas ut', str_contains( $coverage, 'räknas därför inte: <strong>Offert</strong>' ) );
$GLOBALS['__form']['xf_store']     = 1;
$GLOBALS['__form']['xf_retention'] = 14;
$coverage = call( $stats, 'coverage_notice', [ $r30, 0, [ new WP_Post( 12, 'Offert' ) ], '2026-10-02' ] );
check( 'gallring som klipper perioden pekas ut', str_contains( $coverage, 'Offert (14 dagar)' ) );
$GLOBALS['__form'] = xf_test_form();
$coverage = call( $stats, 'coverage_notice', [ $r30, 0, [ new WP_Post( 12, 'Offert' ) ], '2026-10-02' ] );
check( 'ingen varning när gallringen ligger utanför perioden', ! str_contains( $coverage, 'gallringsgränsen' ) );

echo "\nStatistik: följda fält (1.6.0)\n";

// Byggaren: fältvalet finns, är av som standard och visas bara för typer som får följas.
$stats_def = sub_field_def( 'field_xf_f_stats' );
check( 'fältvalet Visa i statistiken finns i byggaren', 'stats' === ( $stats_def['name'] ?? '' ) && 0 === ( $stats_def['default_value'] ?? null ) );
$shown_for = array_map( static fn( $g ) => $g[0]['value'], $stats_def['conditional_logic'] ?? [] );
check( 'och visas bara för val-fält, kryssruta och dolda fält', Relativt_Form::STATS_TYPES === $shown_for && ! in_array( 'text', $shown_for, true ) && ! in_array( 'email', $shown_for, true ) );

$GLOBALS['__form']['xf_fields'][0]['stats'] = 1;                 // jagar (val-knappar)
$GLOBALS['__form']['xf_fields'][1]['stats'] = 1;                 // namn (text) – får INTE följas
$GLOBALS['__form']['xf_fields'][] = [ 'type' => 'checkboxes', 'key' => 'intresse', 'label' => 'Intresse', 'choices' => "a : Automation\nb : Bemanning\nc : Coaching", 'stats' => 1 ];
Relativt_Form::flush_fields_cache();
$by_key = array_column( $engine->get_fields( 12 ), null, 'key' );
check( 'get_fields bär statistikvalet', true === $by_key['jagar']['stats'] && false === $by_key['foretag']['stats'] );
check( 'ett textfält kan aldrig följas, även om valet sparats', false === $by_key['namn']['stats'] );

$payload_st = Relativt_Form_Portability::instance()->build_payload( 12 );
$exp_jagar  = array_values( array_filter( $payload_st['settings']['xf_fields'], static fn( $row ) => 'jagar' === ( $row['key'] ?? '' ) ) )[0] ?? [];
check( 'statistikvalet följer med vid export', 1 === (int) ( $exp_jagar['stats'] ?? 0 ) );

$tracked = $stats->tracked_fields( 0, [ new WP_Post( 12, 'Kontakt' ) ] );
check( 'de följda fälten hittas per formulär', [ 'jagar', 'intresse' ] === array_keys( $tracked[12]['fields'] ?? [] ) && 'Kontakt' === $tracked[12]['title'] );
check( 'med fältets nuvarande val', [ 'foretag' => 'Företag', 'kandidat' => 'Kandidat' ] === $tracked[12]['fields']['jagar']['choices'] );
check( 'inget följs i ett formulär utanför urvalet', [] === $stats->tracked_fields( 99, [ new WP_Post( 12, 'Kontakt' ) ] ) );

$jdef = $tracked[12]['fields']['jagar'];
$cdef = $tracked[12]['fields']['intresse'];
check( 'val räknas på tekniskt värde med dagens etikett', [ 'Företag' ] === Relativt_Form_Stats::answer_labels( $jdef, [ 'value' => 'Företagskund', 'raw' => 'foretag' ] ) );
check( 'borttaget val faller tillbaka på sparad etikett', [ 'Ingenjör' ] === Relativt_Form_Stats::answer_labels( $jdef, [ 'value' => 'Ingenjör', 'raw' => 'ingenjor' ] ) );
check( 'flerval ger en etikett per val', [ 'Automation', 'Coaching' ] === Relativt_Form_Stats::answer_labels( $cdef, [ 'value' => 'Automation, Coaching', 'raw' => 'a, c' ] ) );
check( 'flerval med okänt värde faller tillbaka på sparade etiketter', [ 'Automation', 'Gammalt' ] === Relativt_Form_Stats::answer_labels( $cdef, [ 'value' => 'Automation, Gammalt', 'raw' => 'a, x' ] ) );
check( 'kryssruta räknas som Ja/Nej', [ 'Nej' ] === Relativt_Form_Stats::answer_labels( [ 'type' => 'checkbox' ], [ 'value' => 'Nej', 'raw' => '' ] ) );
check( 'dolt fält räknas på värdet, kapat', 100 === mb_strlen( Relativt_Form_Stats::answer_labels( [ 'type' => 'hidden' ], [ 'value' => str_repeat( 'x', 300 ) ] )[0] ) );
check( 'tomt svar räknas inte som besvarat', [] === Relativt_Form_Stats::answer_labels( $jdef, [ 'value' => '', 'raw' => '' ] ) );

// Databasvägen: _xf_values hämtas bara när något följs, och bara de följda fälten lämnar rows().
foreach ( $db->entries as $id => &$e ) {
	if ( ( $e['meta']['_xf_form_id'] ?? 0 ) === 12 && $id > 5000 ) {
		$e['meta']['_xf_values'] = [
			[ 'key' => 'namn', 'label' => 'Namn', 'type' => 'text', 'value' => 'Hemlig Person', 'raw' => 'Hemlig Person' ],
			[ 'key' => 'epost', 'label' => 'E-post', 'type' => 'email', 'value' => 'hemlig@exempel.se', 'raw' => 'hemlig@exempel.se' ],
			[ 'key' => 'jagar', 'label' => 'Jag är', 'type' => 'buttons', 'value' => 0 === $id % 3 ? 'Kandidat' : 'Företag', 'raw' => 0 === $id % 3 ? 'kandidat' : 'foretag' ],
		];
	}
}
unset( $e );
$db->queries = [];
$tk          = [ 12 => [ 'jagar', 'intresse' ] ];
$rows_t      = iterator_to_array( call( $stats, 'rows', [ '2026-09-03', '2026-10-02', 0, $tk ] ), false );
$metaq_t     = array_values( array_filter( $db->queries, static fn( $q ) => str_contains( $q, 'post_id IN' ) ) );
check( 'fältvärdena hämtas när något fält följs', str_contains( $metaq_t[0], "'_xf_values'" ) );
check( 'bara de följda fälten följer med', [ 'jagar' ] === array_keys( $rows_t[0]['answers'] ) );
check( 'namn och e-post lämnar aldrig rows()', ! str_contains( serialize( $rows_t ), 'Hemlig' ) && ! str_contains( serialize( $rows_t ), 'hemlig@' ) );
$db->queries = [];
iterator_to_array( call( $stats, 'rows', [ '2026-09-03', '2026-10-02', 0, [] ] ), false );
check( 'utan följda fält hämtas inga fältvärden', ! str_contains( implode( ' ', $db->queries ), '_xf_values' ) );

$GLOBALS['__transients'] = [];
$rep_t = $stats->report( $r30, 0, $tracked );
$jag   = $rep_t['answers'][12]['jagar'] ?? [];
check( 'fördelningen räknas', $jag['base'] === $jag['answered'] && $jag['values']['Företag'] + $jag['values']['Kandidat'] === $jag['base'] && $jag['values']['Företag'] > $jag['values']['Kandidat'] );
check( 'fält utan svar får ändå ett tomt resultat', 0 === ( $rep_t['answers'][12]['intresse']['answered'] ?? -1 ) && $jag['base'] === $rep_t['answers'][12]['intresse']['base'] );
$db->queries = [];
$stats->report( $r30, 0, [] );
check( 'att slå på eller av ett fält bryter cachen', count( $db->queries ) > 1 );

$rep_t['prev'] = null;
$html_t = $stats->render_report( $rep_t, $r30, 0, $tracked );
check( 'formulärsvaren får en egen sektion', str_contains( $html_t, '<h2 class="xf-section">Formulärsvar</h2>' ) && str_contains( $html_t, '<h3>Jag är</h3>' ) );
check( 'med svaren och deras andelar', str_contains( $html_t, '>Företag<' ) && str_contains( $html_t, '>Kandidat<' ) );
check( 'ej besvarat visas och förklaras', str_contains( $html_t, '>Ej besvarat<' ) && str_contains( $html_t, 'dolt av ett villkor' ) );
check( 'flerval förklarar att andelarna kan summera över 100 %', str_contains( $html_t, 'Flera val möjliga' ) );
$two = $tracked + [ 14 => [ 'title' => 'Offert', 'fields' => [ 'roll' => [ 'label' => 'Roll', 'type' => 'select', 'choices' => [] ] ] ] ];
check( 'med flera formulär står formulärnamnet i rubriken', str_contains( $stats->render_report( $rep_t, $r30, 0, $two ), '<h3>Jag är · Kontakt</h3>' ) );
check( 'utan följda fält visas en hänvisning till byggaren', str_contains( $stats->render_report( $rep_t, $r30, 0, [] ), 'Inga fält följs' ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();
$GLOBALS['__transients'] = [];

unset( $GLOBALS['wpdb'] );
$GLOBALS['__transients'] = [];


echo "\nAutofyll / autocomplete (1.8.0)\n";

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();
$f18 = [];
foreach ( $engine->get_fields( 12 ) as $f ) {
	$f18[ $f['key'] ] = $f;
}
check( 'namnfältet gissas till name', 'name' === $engine->autocomplete_for( $f18['namn'] ) );
check( 'företagsfältet gissas till organization', 'organization' === $engine->autocomplete_for( $f18['foretag'] ) );
check( 'e-post och telefon efter typen', 'email' === $engine->autocomplete_for( $f18['epost'] ) && 'tel' === $engine->autocomplete_for( $f18['telefon'] ) );
check( 'textrutor och val får inget', '' === $engine->autocomplete_for( $f18['meddelande'] ) && '' === $engine->autocomplete_for( $f18['behov'] ) );
check( 'okända textfält gissas inte', '' === $engine->autocomplete_for( [ 'type' => 'text', 'key' => 'ordernummer', 'autocomplete' => '' ] ) );
check( 'nycklar med bindestreck känns igen', 'given-name' === $engine->autocomplete_for( [ 'type' => 'text', 'key' => 'for-namn' ] ) && 'postal-code' === $engine->autocomplete_for( [ 'type' => 'text', 'key' => 'post_nummer' ] ) );

$GLOBALS['__form']['xf_fields'][1]['autocomplete'] = 'off';
$GLOBALS['__form']['xf_fields'][2]['autocomplete'] = 'organization-title';
$GLOBALS['__form']['xf_fields'][3]['autocomplete'] = '" onfocus="alert(1)';
Relativt_Form::flush_fields_cache();
$f18 = [];
foreach ( $engine->get_fields( 12 ) as $f ) {
	$f18[ $f['key'] ] = $f;
}
check( 'valet Inget stänger av gissningen', '' === $engine->autocomplete_for( $f18['namn'] ) );
check( 'ett uttryckligt val vinner över gissningen', 'organization-title' === $engine->autocomplete_for( $f18['foretag'] ) );
check( 'okända värden rensas bort i get_fields', '' === $f18['epost']['autocomplete'] && 'email' === $engine->autocomplete_for( $f18['epost'] ) );

$html18 = $render->invoke( $engine, 12, [], '' );
check( 'valet Inget ger inget attribut', (bool) preg_match( '/name="fields\[namn\]"[^>]*>/', $html18, $m18 ) && ! str_contains( $m18[0], 'autocomplete' ), $m18[0] ?? '' );
check( 'uttryckligt val renderas', (bool) preg_match( '/name="fields\[foretag\]"[^>]*autocomplete="organization-title"/', $html18 ) );
check( 'e-post behåller autocomplete och tangentbord', (bool) preg_match( '/name="fields\[epost\]"[^>]*inputmode="email"[^>]*autocomplete="email"/', $html18 ) );
check( 'inget skadligt värde når markupen', ! str_contains( $html18, 'alert(1)' ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();
$html18 = $render->invoke( $engine, 12, [], '' );
check( 'befintliga formulär får autocomplete utan att öppnas', (bool) preg_match( '/name="fields\[namn\]"[^>]*autocomplete="name"/', $html18 ) && (bool) preg_match( '/name="fields\[foretag\]"[^>]*autocomplete="organization"/', $html18 ) );

$def18 = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
$by18  = array_column( json_decode( wp_json_encode( $def18['fields'] ), true ), 'autocomplete', 'key' );
check( 'headless-definitionen har färdigt autocomplete-värde', 'name' === ( $by18['namn'] ?? null ) && '' === ( $by18['meddelande'] ?? null ) );
check( 'valet följer med i JSON-exporten', array_key_exists( 'autocomplete', Relativt_Form_Portability::instance()->build_payload( 12 )['settings']['xf_fields'][0] ) );

echo "\nIP-adress och gallring (1.8.0)\n";

$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
unset( $GLOBALS['__form']['xf_log_ip'] );
check( 'IP-adressen sparas inte som standard', '' === call( $engine, 'collect_meta', [ 12, [] ] )['ip'] );
$GLOBALS['__form']['xf_log_ip'] = 1;
check( 'men går att slå på', '198.51.100.7' === call( $engine, 'collect_meta', [ 12, [] ] )['ip'] );

unset( $GLOBALS['__form']['xf_retention'] );
check( 'formulär utan gallringstid gallras efter 365 dagar, som byggaren visar', 365 === $engine->retention_days( 12 ) );
$GLOBALS['__form']['xf_retention'] = 0;
check( 'uttryckligt 0 betyder fortfarande aldrig', 0 === $engine->retention_days( 12 ) );
$GLOBALS['__form'] = xf_test_form();

echo "\nSamtyckesrutan sparas (1.8.0)\n";

check( 'utan samtyckesruta sparas inget samtycke', '' === call( $engine, 'collect_meta', [ 12, [ 'xf_consent' => 1 ] ] )['consent'] );
$GLOBALS['__form']['xf_consent_box'] = 1;
$consent18 = call( $engine, 'collect_meta', [ 12, [ 'xf_consent' => 1 ] ] )['consent'];
check( 'ikryssad ruta sparas med texten som gällde', str_starts_with( $consent18, 'Godkänt: Genom att klicka på Skicka meddelande' ), $consent18 );
check( 'texten sparas utan html', ! str_contains( $consent18, '<' ) && str_contains( $consent18, 'integritetspolicy' ) );
check( 'oikryssad ruta sparar inget', '' === call( $engine, 'collect_meta', [ 12, [] ] )['consent'] );
$mail18 = call( $engine, 'mail_body', [ 12, $foretag['values'], call( $engine, 'collect_meta', [ 12, [ 'xf_consent' => 1 ] ] ) ] );
check( 'samtycket står i mailet', str_contains( $mail18, '>Samtycke<' ) && str_contains( $mail18, 'Godkänt:' ) );
$GLOBALS['__form'] = xf_test_form();

echo "\nIntegritetsverktygen (1.8.0)\n";

check( 'exporten registreras', is_callable( $engine->register_privacy_exporter( [] )['relativt-formular']['callback'] ?? null ) );
check( 'raderingen registreras', is_callable( $engine->register_privacy_eraser( [] )['relativt-formular']['callback'] ?? null ) );
check( 'båda hänger på WordPress filter', in_array( 'register_privacy_exporter', hooked_methods( 'wp_privacy_personal_data_exporters' ), true ) && in_array( 'register_privacy_eraser', hooked_methods( 'wp_privacy_personal_data_erasers' ), true ) );

$entry18 = static fn( string $email, string $extra = '' ) => [
	'_xf_form_id' => 12,
	'_xf_email'   => $email,
	'_xf_values'  => array_values( array_filter( [
		[ 'key' => 'namn', 'label' => 'Namn', 'type' => 'text', 'value' => 'Anna Andersson' ],
		[ 'key' => 'epost', 'label' => 'E-post', 'type' => 'email', 'value' => $email ],
		'' !== $extra ? [ 'key' => 'epost2', 'label' => 'Faktura-e-post', 'type' => 'email', 'value' => $extra ] : null,
		[ 'key' => 'meddelande', 'label' => 'Meddelande', 'type' => 'textarea', 'value' => 'Kontakta gärna anna@exempel.se' ],
	] ) ),
	'_xf_meta'    => [ 'date' => '2026-10-01', 'time' => '09:30', 'page' => 'https://exempel.se/kontakt/', 'consent' => 'Godkänt: text', 'ip' => '', 'ua' => 'Firefox', 'utm' => [ 'utm_source' => 'google' ] ],
];
$GLOBALS['__postmeta'] = [
	501 => $entry18( 'Anna@Exempel.se' ),
	502 => $entry18( 'bo@exempel.se', 'anna@exempel.se' ), // adressen i ett annat e-postfält
	503 => $entry18( 'cecilia@exempel.se' ),                // nämner adressen bara i meddelandet
];
$GLOBALS['__get_posts'] = static function ( $args ) {
	$GLOBALS['__privacy_args'] = $args;
	return array_keys( $GLOBALS['__postmeta'] );
};

$exp18 = $engine->privacy_export( 'anna@exempel.se', 1 );
$ids18 = array_column( $exp18['data'], 'item_id' );
$mq18 = $GLOBALS['__privacy_args']['meta_query'] ?? [];
check( 'frågan söker i både första e-postfältet och alla fältvärden', 'OR' === ( $mq18['relation'] ?? '' ) && 'anna@exempel.se' === ( $mq18[0]['value'] ?? '' ) && '"anna@exempel.se"' === ( $mq18[1]['value'] ?? '' ) && 'LIKE' === ( $mq18[1]['compare'] ?? '' ) );
check( 'och läser i omgångar', 50 === ( $GLOBALS['__privacy_args']['posts_per_page'] ?? 0 ) && 1 === ( $GLOBALS['__privacy_args']['paged'] ?? 0 ) );
check( 'inskick med adressen i något e-postfält exporteras, oavsett versaler', [ 'xf-entry-501', 'xf-entry-502' ] === $ids18, implode( ',', $ids18 ) );
check( 'en adress som bara nämns i ett meddelande räknas inte', ! in_array( 'xf-entry-503', $ids18, true ) );
$data18 = array_column( $exp18['data'][0]['data'] ?? [], 'value', 'name' );
check( 'exporten har formulär, tid och fältvärden', 'Kontaktformulär' === ( $data18['Formulär'] ?? '' ) && '2026-10-01 09:30' === ( $data18['Inskickat'] ?? '' ) && 'Anna Andersson' === ( $data18['Namn'] ?? '' ) );
check( 'och metadata med svenska etiketter', 'Godkänt: text' === ( $data18['Samtycke'] ?? '' ) && 'google' === ( $data18['Kampanjkälla'] ?? '' ) && 'Firefox' === ( $data18['Webbläsare'] ?? '' ) );
check( 'tomma värden utelämnas', ! isset( $data18['IP-adress'] ) );
check( 'en ofull omgång är klar', true === $exp18['done'] );
check( 'en ogiltig adress söker inte alls', [] === $engine->privacy_export( 'inte-en-adress', 1 )['data'] );

add_filter( 'relativt_form_privacy_erase', static fn( $erase, $id ) => 502 !== $id, 10, 2 );
$GLOBALS['__deleted'] = [];
$era18 = $engine->privacy_erase( 'anna@exempel.se', 1 );
check( 'raderingen tar bort inskicken helt', [ 501 ] === $GLOBALS['__deleted'], implode( ',', $GLOBALS['__deleted'] ) );
check( 'filtret kan hålla kvar ett inskick, och det redovisas', true === $era18['items_removed'] && true === $era18['items_retained'] && str_contains( implode( ' ', $era18['messages'] ), '1 formulärinskick behölls' ) );
check( 'inskick utan adressen rörs inte', isset( $GLOBALS['__postmeta'][503] ) );
remove_all_filters( 'relativt_form_privacy_erase' );

// En full omgång där inget kan raderas får inte hålla verktyget kvar för evigt.
$GLOBALS['__postmeta'] = [];
for ( $i = 600; $i < 650; $i++ ) {
	$GLOBALS['__postmeta'][ $i ] = $entry18( 'anna@exempel.se' );
}
add_filter( 'relativt_form_privacy_erase', static fn() => false );
$era18 = $engine->privacy_erase( 'anna@exempel.se', 1 );
check( 'full omgång utan raderingar avslutas', true === $era18['done'] && false === $era18['items_removed'] );
remove_all_filters( 'relativt_form_privacy_erase' );
$era18 = $engine->privacy_erase( 'anna@exempel.se', 1 );
check( 'full omgång med raderingar fortsätter', false === $era18['done'] && true === $era18['items_removed'] );

unset( $GLOBALS['__get_posts'] );
$GLOBALS['__postmeta'] = [];
$GLOBALS['__deleted']  = [];

echo "\nRelativt Cookie Consent: samtyckesversionen (1.8.0)\n";

check( 'utan samtyckesversion skickas ingen', ! isset( xf_read_config()['rccConsentVersion'] ) );
if ( ! defined( 'RCC_VERSION' ) ) {
	define( 'RCC_VERSION', '1.2.0' );
}
if ( ! function_exists( 'rcc_get_settings' ) ) {
	function rcc_get_settings() { return $GLOBALS['__rcc_settings'] ?? []; }
}
$GLOBALS['__rcc_settings'] = [ 'consent_version' => '3' ];
$cfg18 = xf_read_config();
check( 'med cookie-pluginet följer kaknamnet med', 'relativt_cookie_consent' === ( $cfg18['rccCookie'] ?? '' ) );
check( 'och samtyckesversionen, som heltal', 3 === ( $cfg18['rccConsentVersion'] ?? null ) );
$GLOBALS['__rcc_settings'] = [];
check( 'saknad version räknas som 1, som i cookie-pluginet', 1 === ( xf_read_config()['rccConsentVersion'] ?? null ) );

echo "\nFältgrupperna utanför formulärredigeraren (1.8.2)\n";

$hooked182 = array_values( array_filter(
	$GLOBALS['__hooks'],
	static fn( $h ) => 'acf/load_field_groups' === $h['hook'] && is_array( $h['callback'] ) && 'scope_field_groups' === $h['callback'][1]
) );
check( 'filtret hängs på acf/load_field_groups efter ACF:s lokala grupper', 1 === count( $hooked182 ) && $hooked182[0]['priority'] > 20 );

$groups182 = [
	[ 'key' => 'group_sajtens_egna', 'title' => 'Sidinställningar' ],
	[ 'key' => 'group_xf_fields', 'title' => 'Fält' ],
	[ 'key' => 'group_xf_settings', 'title' => 'Inställningar' ],
];
$keys182 = static fn( $groups ) => array_column( $groups, 'key' );
$all182  = [ 'group_sajtens_egna', 'group_xf_fields', 'group_xf_settings' ];
$was_admin182 = $GLOBALS['__is_admin'] ?? null;

$GLOBALS['__is_admin'] = false;
check( 'frontend och sidbyggare: bara sajtens egna grupper', [ 'group_sajtens_egna' ] === $keys182( $engine->scope_field_groups( $groups182 ) ) );

$GLOBALS['__is_admin'] = true;
$GLOBALS['__screen']   = (object) [ 'base' => 'post', 'post_type' => 'relativt_form' ];
check( 'formulärredigeraren: alla grupper', $all182 === $keys182( $engine->scope_field_groups( $groups182 ) ) );

$GLOBALS['__screen'] = (object) [ 'base' => 'post', 'post_type' => 'page' ];
check( 'andra skärmar i wp-admin: formulärets grupper döljs', [ 'group_sajtens_egna' ] === $keys182( $engine->scope_field_groups( $groups182 ) ) );

unset( $GLOBALS['__screen'] );
check( 'innan skärmen är satt lämnas listan orörd', $all182 === $keys182( $engine->scope_field_groups( $groups182 ) ) );

$GLOBALS['__doing_ajax'] = true;
$_REQUEST['action']      = 'acf/validate_save_post';
check( 'ACF:s egna AJAX-anrop: alla grupper', $all182 === $keys182( $engine->scope_field_groups( $groups182 ) ) );
$_REQUEST['action'] = 'ct_get_dynamic_data';
check( 'andra AJAX-anrop: formulärets grupper döljs', [ 'group_sajtens_egna' ] === $keys182( $engine->scope_field_groups( $groups182 ) ) );
unset( $_REQUEST['action'], $GLOBALS['__doing_ajax'] );

$GLOBALS['__is_admin'] = false;
check( 'annat än en lista släpps igenom', null === $engine->scope_field_groups( null ) );
if ( null === $was_admin182 ) {
	unset( $GLOBALS['__is_admin'] );
} else {
	$GLOBALS['__is_admin'] = $was_admin182;
}

echo "\nKrokar för tillägg (1.9.0)\n";

$hooks190 = [ 'relativt_form_errors', 'relativt_form_values', 'relativt_form_mail_body', 'relativt_form_submitted' ];
$reset190 = static function () use ( $hooks190 ): void {
	foreach ( $hooks190 as $h ) {
		remove_all_filters( $h );
	}
	$GLOBALS['__transients'] = [];
	$GLOBALS['__mail']       = [];
	$GLOBALS['__posts']      = [];
	$GLOBALS['__saved_meta'] = [];
};
/** Det senast sparade inskicket: [ 'values' => …, 'meta' => … ]. */
$saved190 = static function (): array {
	$last = end( $GLOBALS['__saved_meta'] );
	return [ 'values' => $last['_xf_values'] ?? null, 'meta' => $last['_xf_meta'] ?? null ];
};
$cart190 = [ 'varukorg' => [ [ 'sku' => 'A-1', 'antal' => 2 ] ] ];

// Utan lyssnare: `extra` i nyttolasten används aldrig av motorn.
$reset190();
$res_plain = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
$plain     = $saved190();
$mail_plain = $GLOBALS['__mail'][0] ?? null;

$reset190();
$res_extra = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'extra' => $cart190 + [ 'skadlig' => '<script>alert(1)</script>' ] ] ) ) );
$with      = $saved190();
$mail_with = $GLOBALS['__mail'][0] ?? null;

check( 'utan lyssnare: inskicket går igenom som förut', 200 === $res_plain->status && 200 === $res_extra->status );
check( 'utan lyssnare: extra ändrar inte de sparade värdena', null !== $plain['values'] && $plain['values'] === $with['values'] );
// Klockslaget kan hinna slå om mellan de två inskicken – det jämförs inte.
$no_clock = static fn( $x ) => is_array( $x ) ? array_diff_key( $x, [ 'date' => 1, 'time' => 1 ] ) : $x;
$no_time  = static fn( $m ) => is_array( $m ) ? preg_replace( '/\b\d{2}:\d{2}\b|\b\d{4}-\d{2}-\d{2}\b/', '', (string) $m['body'] ) . serialize( [ $m['to'], $m['subject'], $m['headers'] ] ) : null;
check( 'utan lyssnare: extra ändrar inte metadatan', null !== $plain['meta'] && $no_clock( $plain['meta'] ) === $no_clock( $with['meta'] ) );
check( 'utan lyssnare: extra ändrar inte mailet', null !== $mail_plain && $no_time( $mail_plain ) === $no_time( $mail_with ) );
check( 'utan lyssnare: de sparade värdena är exakt valideringens', $plain['values'] === $engine->validate( 12, xf_submit_body()['fields'] )['values'] );

// relativt_form_errors
$reset190();
$seen = null;
add_filter( 'relativt_form_errors', function ( $errors, $form_id, $body ) use ( &$seen ) {
	$seen = [ $errors, $form_id, $body ];
	if ( empty( $body['extra']['varukorg'] ) ) {
		$errors['varukorg'] = 'Varukorgen är tom.';
	}
	return $errors;
}, 10, 3 );
$fired = false;
add_action( 'relativt_form_submitted', function () use ( &$fired ) { $fired = true; }, 10, 5 );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'errors: får motorns fel, formulärets id och hela inskicket', [] === $seen[0] && 12 === $seen[1] && 'anna@exempel.se' === ( $seen[2]['fields']['epost'] ?? '' ) );
check( 'errors: ett eget fel stoppar inskicket med 422 och egen nyckel', 422 === $res->status && 'Varukorgen är tom.' === ( $res->data['errors']['varukorg'] ?? '' ) );
check( 'errors: ingenting sparas, inget mail, ingen submitted-åtgärd', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] && ! $fired );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'jagar' => 'foretag' ] ] ) ) );
check( 'errors: motorns egna fel följer med till filtret', isset( $seen[0]['namn'], $seen[0]['epost'] ) && isset( $res->data['errors']['namn'], $res->data['errors']['varukorg'] ) );

$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'extra' => $cart190 ] ) ) );
check( 'errors: extra når filtret och inskicket går igenom', 200 === $res->status && $cart190 === ( $seen[2]['extra'] ?? null ) );

$seen = null;
$engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'xf_website' => 'spam' ] ) ) );
check( 'errors: körs aldrig för honungsfällan', null === $seen );

// relativt_form_values
$reset190();
$order = [];
add_filter( 'relativt_form_values', function ( $values, $form_id, $body ) use ( &$order ) {
	$order[] = 'values';
	$values[] = [ 'key' => 'tillagg_varukorg', 'label' => 'Varukorg', 'type' => 'textarea', 'raw' => '2 × A-1', 'value' => '2 × A-1' ];
	return $values;
}, 10, 3 );
add_filter( 'relativt_form_mail_body', function ( $html ) use ( &$order ) { $order[] = 'mail'; return $html; }, 10, 4 );

$res  = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'extra' => $cart190 ] ) ) );
$row  = end( $saved190()['values'] );
$mail = $GLOBALS['__mail'][0] ?? [ 'body' => '' ];
check( 'values: körs före både lagring och mail', [ 'values', 'mail' ] === $order && 1 === count( $GLOBALS['__posts'] ) );
check( 'values: den tillagda raden sparas i inskicket', 'tillagg_varukorg' === ( $row['key'] ?? '' ) );
check( 'values: och står i mailet', str_contains( $mail['body'], 'Varukorg' ) && str_contains( $mail['body'], '2 × A-1' ) );
$GLOBALS['__postmeta'][ 1001 ]['_xf_values'] = $saved190()['values'];
$privacy = call( $engine, 'privacy_data', [ 1001 ] );
check( 'values: och i integritetsexporten', in_array( [ 'name' => 'Varukorg', 'value' => '2 × A-1' ], $privacy, true ) );
unset( $GLOBALS['__postmeta'][ 1001 ] );

/*
 * Tillagda rader ligger i samma lista som formulärets fält, så
 * mottagarreglerna ser dem. Regler kan bara väljas för byggarens fält, så
 * det händer bara när ett tillägg skriver över ett befintligt fält.
 */
$reset190();
add_filter( 'relativt_form_values', function ( $values ) {
	foreach ( $values as &$v ) {
		if ( 'jagar' === $v['key'] ) {
			$v['raw']   = 'kandidat';
			$v['value'] = 'Kandidat';
		}
	}
	return $values;
} );
$engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'values: mottagarreglerna läser de filtrerade värdena', [ 'rekrytering@exempel.se' ] === ( $GLOBALS['__mail'][0]['to'] ?? null ) );

// relativt_form_mail_body
$reset190();
$mail_args = null;
add_filter( 'relativt_form_mail_body', function ( $html, $form_id, $values, $meta ) use ( &$mail_args ) {
	$mail_args = [ $html, $form_id, $values, $meta ];
	return str_replace( '</body>', '<p>Tillägg</p></body>', $html );
}, 10, 4 );
$engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'mail_body: får mailets HTML, id, värden och metadata', str_starts_with( (string) $mail_args[0], '<!doctype html>' ) && 12 === $mail_args[1] && is_array( $mail_args[2] ) && 'google' === ( $mail_args[3]['utm']['utm_source'] ?? '' ) );
check( 'mail_body: det filtrerade mailet är det som skickas', str_contains( $GLOBALS['__mail'][0]['body'] ?? '', '<p>Tillägg</p></body>' ) );

// relativt_form_submitted
$reset190();
$args190 = null;
add_filter( 'relativt_form_values', function ( $values ) {
	$values[] = [ 'key' => 'tillagg_ordernr', 'label' => 'Ordernummer', 'type' => 'text', 'raw' => 'X-1', 'value' => 'X-1' ];
	return $values;
} );
add_action( 'relativt_form_submitted', function ( ...$args ) use ( &$args190 ) { $args190 = $args; }, 10, 5 );
$engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'submitted: id, filtrerade värden, metadata, inskickets id och mailstatus', 12 === $args190[0] && 'tillagg_ordernr' === ( end( $args190[1] )['key'] ?? '' ) && is_array( $args190[2] ) && 1001 === $args190[3] && true === $args190[4] );

$GLOBALS['__form']['xf_store'] = 0;
$args190 = null;
$engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
$GLOBALS['__form']['xf_store'] = 1;
check( 'submitted: inskicks-id 0 när lagring är av', is_array( $args190 ) && 0 === $args190[3] && true === $args190[4] );

$reset190();

echo "\nTelefonfält med landsväljare (1.12.0)\n";

$render_form_method = new ReflectionMethod( $engine, 'render_form' );
xf_accessible( $render_form_method );
$render_phone = static function ( array $field, array $presets = [] ) use ( $engine, $render_form_method ): string {
	$GLOBALS['__form']['xf_fields'] = [ array_merge( [ 'type' => 'tel', 'key' => 'mobil', 'label' => 'Mobil' ], $field ) ];
	Relativt_Form::flush_fields_cache();
	return (string) $render_form_method->invoke( $engine, 12, $presets, '' );
};

// Av som standard: ett vanligt telefonfält ger exakt samma markup som före 1.12.0.
$plain_tel = $render_phone( [] );
check( 'utan valet är telefonfältet ett vanligt fält', ! str_contains( $plain_tel, 'xf-phone' ) && str_contains( $plain_tel, 'type="tel"' ) );
check( 'valet går inte att slå på för andra typer', ! str_contains( $render_phone( [ 'type' => 'text', 'phone_country' => 1 ] ), 'xf-phone' ) );

$cc = $render_phone( [ 'phone_country' => 1 ] );
check( 'landsväljaren renderar rullista och nummerfält', str_contains( $cc, 'class="xf-phone"' ) && str_contains( $cc, 'class="xf-phone-select"' ) && str_contains( $cc, 'xf-phone-input' ) );
check( 'numret behåller fältets id och namn, rullistan saknar namn', 1 === preg_match( '/<input class="xf-input xf-phone-input" type="tel" id="([^"]+)" name="fields\[mobil\]"/', $cc, $m_cc ) && ! preg_match( '/<select[^>]*\sname=/', $cc ) );
check( 'rullistan är en hjälpkontroll som aldrig skickas med', str_contains( $cc, 'data-xf-aux' ) );
check( 'etiketten pekar på numret, inte på rullistan', str_contains( $cc, 'for="' . $m_cc[1] . '"' ) );
check( 'rullistan har ett tillgängligt namn', str_contains( $cc, 'aria-label="Land och landsnummer"' ) );
check( 'numret är förifyllt med Sverige som standard', str_contains( $cc, 'value="+46 "' ) && str_contains( $cc, '<option value="SE" data-dial="46" data-flag="🇸🇪" selected="selected">Sverige (+46)</option>' ) );
check( 'rullistans texter börjar med landsnamnet, så att skriv-för-att-välja fungerar', ! preg_match( '/<option[^>]*>[^A-Za-zÅÄÖåäö]/u', $cc ) );
check( 'flaggan visas från start', str_contains( $cc, '<span class="xf-phone-flag" aria-hidden="true">🇸🇪</span>' ) );
check( 'tangentbord och autofyll är de samma som i ett vanligt telefonfält', str_contains( $cc, 'inputmode="tel"' ) && str_contains( $cc, 'autocomplete="tel"' ) );

$no = $render_phone( [ 'phone_country' => 1, 'phone_default' => 'NO' ] );
check( 'förvalt land styr förifyllnaden och valet', str_contains( $no, 'value="+47 "' ) && str_contains( $no, 'value="NO" data-dial="47" data-flag="🇳🇴" selected="selected"' ) );
check( 'okänt förvalt land faller tillbaka på Sverige', str_contains( $render_phone( [ 'phone_country' => 1, 'phone_default' => 'ZZ' ] ), 'value="+46 "' ) );

$preset = $render_phone( [ 'phone_country' => 1 ], [ 'mobil' => '+45 12 34 56 78' ] );
check( 'ett förvalt nummer från ett annat land väljer det landet', str_contains( $preset, 'value="+45 12 34 56 78"' ) && str_contains( $preset, 'value="DK" data-dial="45" data-flag="🇩🇰" selected="selected"' ) );
$preset_national = $render_phone( [ 'phone_country' => 1 ], [ 'mobil' => '070-123 45 67' ] );
check( 'ett förvalt nummer utan landsnummer lämnas orört', str_contains( $preset_national, 'value="070-123 45 67"' ) && str_contains( $preset_national, 'value="SE" data-dial="46" data-flag="🇸🇪" selected="selected"' ) );

$required = $render_phone( [ 'phone_country' => 1, 'required' => 1 ] );
check( 'obligatoriskt följer med på numret och inte på rullistan', 1 === preg_match( '/xf-phone-input"[^>]*\srequired>/', $required ) && ! preg_match( '/<select[^>]*required/', $required ) );

// Flaggan och landsnumret för några länder, så att listan inte glider isär.
$countries = Relativt_Form::phone_countries();
check( 'listan börjar med Norden', array_slice( array_keys( $countries ), 0, 5 ) === [ 'SE', 'NO', 'DK', 'FI', 'IS' ] );
check( 'landsnumren är bara siffror och börjar aldrig på noll', array_reduce( $countries, static fn( $ok, $c ) => $ok && preg_match( '/^[1-9]\d{0,3}$/', $c['dial'] ), true ) );
check( 'varje land har en tvåbokstavskod och ett namn', array_reduce( array_keys( $countries ), static fn( $ok, $iso ) => $ok && preg_match( '/^[A-Z]{2}$/', $iso ) && '' !== $countries[ $iso ]['name'], true ) );

// Valideringen är oförändrad: numret är en vanlig sträng.
$GLOBALS['__form']['xf_fields'] = [ [ 'type' => 'tel', 'key' => 'mobil', 'label' => 'Mobil', 'phone_country' => 1 ] ];
Relativt_Form::flush_fields_cache();
$cc_ok = $engine->validate( 12, [ 'mobil' => '+46701234567' ] );
check( 'ett svenskt nummer med landsnummer sparas som förut', 'mobil' === ( $cc_ok['values'][0]['key'] ?? '' ) && '0701234567' === $cc_ok['values'][0]['value'] && ! $cc_ok['errors'] );
$cc_no = $engine->validate( 12, [ 'mobil' => '+4791234567' ] );
check( 'ett norskt nummer sparas internationellt', '+4791234567' === ( $cc_no['values'][0]['value'] ?? '' ) && ! $cc_no['errors'] );
$cc_bad = $engine->validate( 12, [ 'mobil' => 'ring mig' ] );
check( 'text avvisas med samma meddelande som förut', ( $cc_bad['errors']['mobil'] ?? '' ) === $engine->messages()['tel'] );

// get_fields: flaggan följer typen, så ett fält som byter typ inte får landsväljare i smyg.
$gf = $engine->get_fields( 12 );
check( 'get_fields bär landsväljaren på telefonfält', true === $gf[0]['phone_country'] && '' === $gf[0]['phone_default'] );
$GLOBALS['__form']['xf_fields'] = [ [ 'type' => 'text', 'key' => 'mobil', 'label' => 'Mobil', 'phone_country' => 1, 'phone_default' => 'NO' ] ];
Relativt_Form::flush_fields_cache();
check( 'men inte på andra typer', false === $engine->get_fields( 12 )[0]['phone_country'] );

// Filtren.
$hooks_before = $GLOBALS['__hooks'];
add_filter( 'relativt_form_phone_countries', static function ( array $list ): array {
	$list['XX'] = [ 'name' => 'Testland', 'dial' => '+999' ];     // plus rensas bort
	$list['yy'] = [ 'name' => '', 'dial' => '98' ];               // utan namn: släpps inte in
	$list['ZZ'] = [ 'name' => 'Nolland', 'dial' => '0123' ];      // landsnummer börjar aldrig på noll
	$list['AAA'] = [ 'name' => 'För lång kod', 'dial' => '12' ];
	unset( $list['IS'] );
	return $list;
} );
$filtered = Relativt_Form::phone_countries();
check( 'filtret kan lägga till land, och landsnumret rensas', ( $filtered['XX']['dial'] ?? '' ) === '999' );
check( 'filtret kan ta bort land', ! isset( $filtered['IS'] ) );
check( 'trasiga poster från filtret släpps inte in', ! isset( $filtered['YY'] ) && ! isset( $filtered['ZZ'] ) && ! isset( $filtered['AAA'] ) );
check( 'ett borttaget land är ingen giltig import', '' === Relativt_Form::clean_country( 'IS' ) && 'XX' === Relativt_Form::clean_country( 'xx' ) );
$GLOBALS['__hooks'] = $hooks_before;

add_filter( 'relativt_form_phone_default_country', static fn() => 'DK' );
check( 'filtret byter standardland för fält utan eget val', str_contains( $render_phone( [ 'phone_country' => 1 ] ), 'value="+45 "' ) );
check( 'men fältets eget val vinner', str_contains( $render_phone( [ 'phone_country' => 1, 'phone_default' => 'FI' ] ), 'value="+358 "' ) );
$GLOBALS['__hooks'] = $hooks_before;

// Export och import.
$GLOBALS['__form']['xf_fields'] = [ [ 'type' => 'tel', 'key' => 'mobil', 'label' => 'Mobil', 'phone_country' => 1, 'phone_default' => 'NO' ] ];
Relativt_Form::flush_fields_cache();
$exported = Relativt_Form_Portability::instance()->build_payload( 12 )['settings']['xf_fields'][0] ?? [];
check( 'landsväljaren och förvalt land följer med i exporten', 1 === (int) ( $exported['phone_country'] ?? 0 ) && 'NO' === ( $exported['phone_default'] ?? '' ) );
$clean_cc = new ReflectionMethod( Relativt_Form_Portability::class, 'clean' );
xf_accessible( $clean_cc );
$port_cc = Relativt_Form_Portability::instance();
check( 'import: ett känt land godkänns', 'NO' === $clean_cc->invoke( $port_cc, 'no', 'country' ) );
check( 'import: ett okänt land eller markup blir tomt', '' === $clean_cc->invoke( $port_cc, '"><script>', 'country' ) && '' === $clean_cc->invoke( $port_cc, [ 'NO' ], 'country' ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nBekräftelsefält (1.13.0)\n";

$confirm_form = static function ( array $extra = [] ): void {
	$GLOBALS['__form']['xf_fields'] = array_merge( [
		[ 'type' => 'text', 'key' => 'namn', 'label' => 'Namn', 'required' => 1 ],
		[ 'type' => 'email', 'key' => 'epost', 'label' => 'E-post', 'required' => 1, 'width' => 'half' ],
		[ 'type' => 'confirm', 'key' => 'epost2', 'label' => 'Bekräfta e-post', 'confirm' => 'epost', 'width' => 'half', 'placeholder' => 'Samma adress igen' ],
	], $extra );
	Relativt_Form::flush_fields_cache();
};
$render_confirm = static function ( array $presets = [] ) use ( $engine, $render_form_method ): string {
	return (string) $render_form_method->invoke( $engine, 12, $presets, '' );
};
$confirm_field = static function ( string $html, string $key ): string {
	return preg_match( '/<div class="xf-field[^"]*" data-xf-key="' . preg_quote( $key, '/' ) . '".*?<p class="xf-error"[^>]*><\/p><\/div>/s', $html, $m ) ? $m[0] : '';
};

// Byggaren.
check( 'typen finns i byggaren', 'Bekräftelse (upprepa fält)' === ( Relativt_Form::field_type_labels()['confirm'] ?? '' ) );
$confirm_def = sub_field_def( 'field_xf_f_confirm' );
check( 'väljaren Ska stämma med finns och visas bara för bekräftelser', 'confirm' === ( $confirm_def['name'] ?? '' ) && 'confirm' === ( $confirm_def['conditional_logic'][0][0]['value'] ?? '' ) && '==' === ( $confirm_def['conditional_logic'][0][0]['operator'] ?? '' ) );
check( 'väljaren fylls med formulärets fält', in_array( 'populate_confirm_choices', hooked_methods( 'acf/prepare_field/key=field_xf_f_confirm' ), true ) );
$hides = static fn( ?array $def ) => in_array( [ 'field' => 'field_xf_f_type', 'operator' => '!=', 'value' => 'confirm' ], $def['conditional_logic'][0] ?? [], true );
check( 'Obligatoriskt och Förvalt värde döljs för bekräftelser', $hides( sub_field_def( 'field_xf_f_required' ) ) && $hides( sub_field_def( 'field_xf_f_default' ) ) );

$confirm_form( [
	[ 'type' => 'textarea', 'key' => 'meddelande', 'label' => 'Meddelande' ],
	[ 'type' => 'select', 'key' => 'amne', 'label' => 'Ämne', 'choices' => "A\nB" ],
	[ 'type' => 'tel', 'key' => 'telefon', 'label' => 'Telefon' ],
] );
$_GET['post'] = 12;
$confirm_choices = $engine->populate_confirm_choices( [ 'choices' => [] ] )['choices'];
check( 'bara enradiga fält går att upprepa', [ 'namn', 'epost', 'telefon' ] === array_keys( $confirm_choices ) );
check( 'med typen i namnet', 'E-post (E-post, epost)' === ( $confirm_choices['epost'] ?? '' ) );
$cond_choices = $engine->populate_field_choices( [ 'choices' => [] ] )['choices'];
check( 'en bekräftelse kan inte styra villkor eller mottagarregler', ! isset( $cond_choices['epost2'] ) && isset( $cond_choices['epost'] ) );
unset( $_GET['post'] );

// get_fields: arvet från originalet.
$confirm_form( [
	[ 'type' => 'tel', 'key' => 'mobil', 'label' => 'Mobil', 'phone_country' => 1, 'phone_default' => 'NO', 'cond_field' => 'namn', 'cond_value' => '' ],
	[ 'type' => 'confirm', 'key' => 'mobil2', 'label' => 'Mobil igen', 'confirm' => 'mobil' ],
	[ 'type' => 'confirm', 'key' => 'borta', 'label' => 'Pekar på inget', 'confirm' => 'finnsinte' ],
	[ 'type' => 'confirm', 'key' => 'sjalv', 'label' => 'Pekar på sig själv', 'confirm' => 'sjalv' ],
	[ 'type' => 'textarea', 'key' => 'meddelande', 'label' => 'Meddelande' ],
	[ 'type' => 'confirm', 'key' => 'medd2', 'label' => 'Textruta igen', 'confirm' => 'meddelande' ],
	[ 'type' => 'confirm', 'key' => 'forval', 'label' => 'Med förval', 'confirm' => 'namn', 'default' => 'Anna', 'stats' => 1, 'required' => 0 ],
] );
$cf = array_column( $engine->get_fields( 12 ), null, 'key' );
check( 'bekräftelsen får originalets typ', 'email' === $cf['epost2']['confirm_type'] && 'epost' === $cf['epost2']['confirm'] );
check( 'och är obligatorisk när originalet är det', true === $cf['epost2']['required'] && true === $cf['forval']['required'] );
check( 'landsväljaren och förvalt land ärvs', true === $cf['mobil2']['phone_country'] && 'NO' === $cf['mobil2']['phone_default'] );
check( 'originalets villkor ärvs när bekräftelsen saknar ett eget', 'namn' === $cf['mobil2']['cond_field'] );
check( 'förval och statistik gäller aldrig en bekräftelse', '' === $cf['forval']['default'] && false === $cf['forval']['stats'] );
check( 'ett borttaget original, sig självt eller en textruta ger inget att bekräfta', '' === $cf['borta']['confirm_type'] && '' === $cf['sjalv']['confirm_type'] && '' === $cf['medd2']['confirm_type'] );
check( 'vanliga fält har tomma bekräftelsenycklar', '' === $cf['epost']['confirm'] && '' === $cf['epost']['confirm_type'] );

// Rendering.
$html_c = $render_confirm( [ 'epost2' => 'smugglad@exempel.se' ] );
$c_html = $confirm_field( $html_c, 'epost2' );
check( 'bekräftelsen ritas som ett e-postfält', str_contains( $c_html, 'type="email"' ) && str_contains( $c_html, 'inputmode="email"' ) && str_contains( $c_html, 'name="fields[epost2]"' ) );
check( 'med samma autofyll som originalet', str_contains( $c_html, 'autocomplete="email"' ) );
check( 'och pekar ut originalet för JS', str_contains( $c_html, 'data-xf-confirm="epost"' ) && str_contains( $c_html, 'data-xf-confirm-type="email"' ) && str_contains( $c_html, 'xf-type-confirm' ) );
check( 'obligatorisk som originalet', str_contains( $c_html, 'data-xf-required="1"' ) && str_contains( $c_html, ' required>' ) );
check( 'etikett, platshållare och bredd är bekräftelsens egna', str_contains( $c_html, '>Bekräfta e-post<' ) && str_contains( $c_html, 'placeholder="Samma adress igen"' ) && str_contains( $c_html, 'xf-field--half' ) );
check( 'förval från shortcode eller förvalt värde fyller aldrig i bekräftelsen', ! str_contains( $c_html, 'smugglad@' ) && ! str_contains( $confirm_field( $html_c, 'forval' ), 'value="Anna"' ) );
$m_html = $confirm_field( $html_c, 'mobil2' );
check( 'en bekräftelse av ett telefonfält med landsväljare får landsväljaren', str_contains( $m_html, 'class="xf-phone"' ) && str_contains( $m_html, 'value="+47 "' ) && str_contains( $m_html, 'autocomplete="tel"' ) );
check( 'och originalets villkor', str_contains( $m_html, 'data-xf-cond-field="namn"' ) );
check( 'en bekräftelse utan giltigt original ritas inte ut', '' === $confirm_field( $html_c, 'borta' ) && '' === $confirm_field( $html_c, 'sjalv' ) && '' === $confirm_field( $html_c, 'medd2' ) && ! str_contains( $html_c, 'data-xf-key="borta"' ) );

// Jämförelsen.
check( 'jämförelse: e-post utan skillnad på versaler och kantmellanrum', $engine->confirm_key( 'email', ' Anna@Exempel.SE ' ) === $engine->confirm_key( 'email', 'anna@exempel.se' ) );
check( 'jämförelse: telefon i normaliserad form', $engine->confirm_key( 'tel', '070-123 45 67' ) === $engine->confirm_key( 'tel', '+46701234567' ) );
check( 'jämförelse: webbadress med och utan schema', $engine->confirm_key( 'url', 'exempel.se/sida' ) === $engine->confirm_key( 'url', 'https://exempel.se/sida' ) );
check( 'jämförelse: text exakt, men flera mellanrum räknas som ett', 'Kund  123' !== 'Kund 123' && $engine->confirm_key( 'text', 'Kund  123' ) === $engine->confirm_key( 'text', 'Kund 123' ) && $engine->confirm_key( 'text', 'abc' ) !== $engine->confirm_key( 'text', 'ABC' ) );
check( 'jämförelse: ett ogiltigt nummer jämförs som det står', '12' === $engine->confirm_key( 'tel', ' 12 ' ) );

// Valideringen.
$confirm_form();
$msg_c = $engine->messages();
check( 'meddelandet finns och kan filtreras som de andra', '' !== ( $msg_c['confirm'] ?? '' ) );
$same = $engine->validate( 12, [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'epost2' => 'ANNA@exempel.se ' ] );
check( 'lika adresser godkänns', ! $same['errors'] );
check( 'bekräftelsen sparas aldrig, originalet som vanligt', null === value_of( $same['values'], 'epost2' ) && 'anna@exempel.se' === value_of( $same['values'], 'epost' ) );
$diff = $engine->validate( 12, [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'epost2' => 'ana@exempel.se' ] );
check( 'olika adresser avvisas på bekräftelsen', $msg_c['confirm'] === ( $diff['errors']['epost2'] ?? '' ) && ! isset( $diff['errors']['epost'] ) );
$empty_c = $engine->validate( 12, [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se' ] );
check( 'tom bekräftelse när originalet är ifyllt ger Fyll i', $msg_c['required'] === ( $empty_c['errors']['epost2'] ?? '' ) );
$bad_orig = $engine->validate( 12, [ 'namn' => 'Anna', 'epost' => 'anna@', 'epost2' => 'annat' ] );
check( 'har originalet ett eget fel säger bekräftelsen ingenting', isset( $bad_orig['errors']['epost'] ) && ! isset( $bad_orig['errors']['epost2'] ) );
$missing_orig = $engine->validate( 12, [ 'namn' => 'Anna' ] );
check( 'tomt obligatoriskt original: felet visas bara där', isset( $missing_orig['errors']['epost'] ) && ! isset( $missing_orig['errors']['epost2'] ) );

// Ordningen spelar ingen roll: bekräftelsen före originalet.
$GLOBALS['__form']['xf_fields'] = [
	[ 'type' => 'confirm', 'key' => 'kundnr2', 'label' => 'Kundnummer igen', 'confirm' => 'kundnr' ],
	[ 'type' => 'text', 'key' => 'kundnr', 'label' => 'Kundnummer' ],
];
Relativt_Form::flush_fields_cache();
check( 'bekräftelse före originalet: lika godkänns', ! $engine->validate( 12, [ 'kundnr' => 'A-123', 'kundnr2' => 'A-123' ] )['errors'] );
check( 'och olika avvisas', isset( $engine->validate( 12, [ 'kundnr' => 'A-123', 'kundnr2' => 'a-123' ] )['errors']['kundnr2'] ) );
check( 'valfritt original som lämnas tomt: tom bekräftelse godkänns', ! $engine->validate( 12, [] )['errors'] );
check( 'men en ifylld bekräftelse av ett tomt original avvisas', $msg_c['confirm'] === ( $engine->validate( 12, [ 'kundnr2' => 'A-123' ] )['errors']['kundnr2'] ?? '' ) );

// Villkor: ett dolt original kontrolleras inte, och då inte heller bekräftelsen.
$GLOBALS['__form']['xf_fields'] = [
	[ 'type' => 'buttons', 'key' => 'kontakt', 'label' => 'Kontakt', 'choices' => "mail : Mail\nring : Ring" ],
	[ 'type' => 'tel', 'key' => 'tel', 'label' => 'Telefon', 'required' => 1, 'cond_field' => 'kontakt', 'cond_value' => 'ring' ],
	[ 'type' => 'confirm', 'key' => 'tel2', 'label' => 'Telefon igen', 'confirm' => 'tel' ],
];
Relativt_Form::flush_fields_cache();
check( 'dolt original: ingen bekräftelse krävs', ! $engine->validate( 12, [ 'kontakt' => 'mail' ] )['errors'] );
check( 'synligt original: telefonnummer i olika form godkänns', ! $engine->validate( 12, [ 'kontakt' => 'ring', 'tel' => '070-123 45 67', 'tel2' => '+46 70 123 45 67' ] )['errors'] );
check( 'och olika nummer avvisas', isset( $engine->validate( 12, [ 'kontakt' => 'ring', 'tel' => '070-123 45 67', 'tel2' => '070-123 45 68' ] )['errors']['tel2'] ) );

// Inskicket: bekräftelsen hamnar varken i mailet eller i det sparade inskicket.
$confirm_form();
$GLOBALS['__transients'] = [];
$GLOBALS['__mail']       = [];
$GLOBALS['__posts']      = [];
$res_c = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'epost2' => 'Anna@exempel.se' ] ] ) ) );
check( 'inskick med rätt bekräftelse går igenom', 200 === $res_c->status && 1 === count( $GLOBALS['__mail'] ) && 1 === count( $GLOBALS['__posts'] ) );
check( 'bekräftelsen syns inte i mailet', ! str_contains( (string) ( $GLOBALS['__mail'][0]['body'] ?? '' ), 'Bekräfta e-post' ) && ! str_contains( (string) ( $GLOBALS['__mail'][0]['body'] ?? '' ), 'Anna@exempel.se' ) );
check( 'och sparas inte med inskicket', ! str_contains( (string) wp_json_encode( $GLOBALS['__posts'], JSON_UNESCAPED_UNICODE ), 'epost2' ) );
$GLOBALS['__transients'] = [];
$res_bad = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'epost2' => 'anna@exempel.com' ] ] ) ) );
check( 'fel bekräftelse svarar 422 med felet på bekräftelsen', 422 === $res_bad->status && isset( $res_bad->data['errors']['epost2'] ) );

// Headless och fältkartan.
$def_c = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
$def_cf = array_column( $def_c['fields'] ?? [], null, 'key' );
check( 'headless: bekräftelsen följer med med originalet och typen', 'epost' === ( $def_cf['epost2']['confirm'] ?? '' ) && 'email' === ( $def_cf['epost2']['confirm_type'] ?? '' ) && 'email' === ( $def_cf['epost2']['autocomplete'] ?? '' ) );
check( 'headless: meddelandet följer med', $msg_c['confirm'] === ( $def_c['messages']['confirm'] ?? '' ) );
ob_start();
call( $engine, 'print_map', [ 12 ] );
$map_c = (string) ob_get_clean();
check( 'fältkartan visar vad bekräftelsen bekräftar', str_contains( $map_c, 'bekräftar E-post, sparas inte' ) );

// Export och import.
$exp_c = array_column( Relativt_Form_Portability::instance()->build_payload( 12 )['settings']['xf_fields'] ?? [], null, 'key' );
check( 'originalets nyckel följer med i exporten', 'epost' === ( $exp_c['epost2']['confirm'] ?? '' ) && 'confirm' === ( $exp_c['epost2']['type'] ?? '' ) );
check( 'import: typen godkänns och nyckeln saneras', 'confirm' === $clean_cc->invoke( $port_cc, 'confirm', 'type' ) && 'epost' === $clean_cc->invoke( $port_cc, 'Epost"><', 'key' ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nUppdateraren\n";

/*
 * 1.12.1: paketet kommer ur ett API-svar. Bara en https-adress hos GitHub
 * under det egna repots sökväg godtas, och zippen installeras bara om dess
 * SHA-256 stämmer med release-texten (och GitHubs egen summa, om den finns).
 */
require_once __DIR__ . '/../includes/class-relativt-form-updater.php';

if ( ! function_exists( 'wp_remote_get' ) ) {
	function wp_remote_get( $url, $args = [] ) {
		$GLOBALS['__remote_calls'][] = [ 'url' => $url, 'args' => $args ];
		return $GLOBALS['__release_response'];
	}
}
if ( ! function_exists( 'download_url' ) ) {
	function download_url( $url, $timeout = 300 ) {
		$GLOBALS['__downloaded'][] = $url;
		$file = tempnam( sys_get_temp_dir(), 'xfpkg' );
		file_put_contents( $file, $GLOBALS['__package_bytes'] );
		return $file;
	}
}

$xf_repo   = 'relativtwebb/relativt-formular';
$xf_bytes  = 'PK-detta-är-den-riktiga-zippen';
$xf_sha    = hash( 'sha256', $xf_bytes );
$xf_good   = 'https://github.com/' . $xf_repo . '/releases/download/v1.13.0/relativt-formular-1.13.0.zip';

/** Ett release-svar från GitHub. */
function xf_release_response( array $over = [] ): array {
	global $xf_good, $xf_sha;
	$asset = array_merge( [ 'name' => 'relativt-formular-1.13.0.zip', 'browser_download_url' => $xf_good, 'digest' => 'sha256:' . $xf_sha ], $over['asset'] ?? [] );
	if ( array_key_exists( 'digest', $over ) ) {
		$asset['digest'] = $over['digest'];
	}
	return [
		'response' => [ 'code' => 200 ],
		'body'     => json_encode( [
			'tag_name'    => 'v1.13.0',
			'zipball_url' => 'https://api.github.com/repos/relativtwebb/relativt-formular/zipball/v1.13.0',
			'body'        => $over['notes'] ?? ( "Ändringar\n\nSHA256: {$xf_sha}" ),
			'published_at' => '2026-10-30T10:00:00Z',
			'assets'      => [ $asset ],
		] ),
	];
}

function xf_updater(): Relativt_Form_Updater {
	global $xf_repo;
	$GLOBALS['__transients'] = [];
	return new Relativt_Form_Updater( '/var/www/wp-content/plugins/relativt-formular/relativt-formular.php', $xf_repo, '1.12.1', '8.0' );
}
function xf_release( Relativt_Form_Updater $u ): ?array {
	return call( $u, 'release' );
}
function xf_offers_update( Relativt_Form_Updater $u ): bool {
	$t = $u->inject_update( (object) [ 'response' => [], 'no_update' => [] ] );
	return isset( $t->response['relativt-formular/relativt-formular.php'] );
}

$GLOBALS['__release_response'] = xf_release_response();
$u = xf_updater();
$r = xf_release( $u );
check( 'en riktig release godtas med paket och summa', is_array( $r ) && $xf_good === $r['zip'] && $xf_sha === $r['sha256'] );
check( 'och uppdateringen erbjuds', xf_offers_update( $u ) );
check( 'uppdateraren hakar på nedladdningen', in_array( 'verify_package', hooked_methods( 'upgrader_pre_download' ), true ) );

// Summan bara i release-texten, eller bara från GitHub, räcker var för sig.
$GLOBALS['__release_response'] = xf_release_response( [ 'digest' => '' ] );
check( 'enbart summan i release-texten räcker', $xf_sha === ( xf_release( xf_updater() )['sha256'] ?? '' ) );
$GLOBALS['__release_response'] = xf_release_response( [ 'notes' => 'Ändringar utan summa' ] );
check( 'enbart GitHubs egen summa räcker', $xf_sha === ( xf_release( xf_updater() )['sha256'] ?? '' ) );

// Ingen summa alls: ingen uppdatering erbjuds.
$GLOBALS['__release_response'] = xf_release_response( [ 'notes' => 'Ändringar utan summa', 'digest' => '' ] );
$u = xf_updater();
check( 'utan kontrollsumma tomt paket', '' === xf_release( $u )['zip'] && '' === xf_release( $u )['sha256'] );
check( 'och ingen uppdatering erbjuds', ! xf_offers_update( $u ) );

// Summorna säger emot varandra.
$GLOBALS['__release_response'] = xf_release_response( [ 'notes' => 'SHA256: ' . str_repeat( 'a', 64 ) ] );
check( 'olika summor i release-texten och hos GitHub ger inget paket', '' === xf_release( xf_updater() )['zip'] );

// Adresser som inte godtas.
$bad_urls = [
	'annan värd'                => 'https://evil.example/' . $xf_repo . '/releases/download/v1.13.0/x.zip',
	'värd med github.com som prefix' => 'https://github.com.evil.example/' . $xf_repo . '/releases/download/v1.13.0/x.zip',
	'http i stället för https'  => 'http://github.com/' . $xf_repo . '/releases/download/v1.13.0/x.zip',
	'annat repo'                => 'https://github.com/angripare/relativt-formular/releases/download/v1.13.0/x.zip',
	'repo-prefix utan snedstreck' => 'https://github.com/' . $xf_repo . '-fork/releases/download/v1.13.0/x.zip',
	'användaruppgifter i adressen' => 'https://github.com@evil.example/' . $xf_repo . '/releases/download/v1.13.0/x.zip',
	'egen port'                 => 'https://github.com:8443/' . $xf_repo . '/releases/download/v1.13.0/x.zip',
	'sökvägstrick'              => 'https://github.com/' . $xf_repo . '/../angripare/x/releases/download/v1/x.zip',
	'ingen adress'              => '',
];
foreach ( $bad_urls as $why => $url ) {
	$GLOBALS['__release_response'] = xf_release_response( [ 'asset' => [ 'browser_download_url' => $url ] ] );
	$u = xf_updater();
	check( "paketadress avvisas: {$why}", '' === xf_release( $u )['zip'] && ! xf_offers_update( $u ) );
}
// Ingen bifogad zip: GitHubs zipball används aldrig, ens med summa i texten.
$no_asset = xf_release_response();
$body     = json_decode( $no_asset['body'], true );
$body['assets'] = [];
$no_asset['body'] = json_encode( $body );
$GLOBALS['__release_response'] = $no_asset;
$u = xf_updater();
check( 'utan bifogad zip erbjuds ingen uppdatering (zipball används aldrig)', '' === xf_release( $u )['zip'] && ! xf_offers_update( $u ) );
$GLOBALS['__release_response'] = xf_release_response( [ 'asset' => [ 'browser_download_url' => 'https://GitHub.com/RelativtWebb/Relativt-Formular/releases/download/v1.13.0/x.zip' ] ] );
check( 'versaler i värd och repo spelar ingen roll', '' !== xf_release( xf_updater() )['zip'] );

// Nedladdningen.
$GLOBALS['__release_response'] = xf_release_response();
$u    = xf_updater();
$meta = [ 'plugin' => 'relativt-formular/relativt-formular.php' ];

$GLOBALS['__package_bytes'] = $xf_bytes;
$GLOBALS['__downloaded']    = [];
$file = $u->verify_package( false, $xf_good, null, $meta );
check( 'ett paket med rätt summa lämnas vidare', is_string( $file ) && file_exists( $file ) && $xf_bytes === file_get_contents( $file ) );
if ( is_string( $file ) ) {
	unlink( $file );
}

$GLOBALS['__package_bytes'] = $xf_bytes . 'x';
$bad = $u->verify_package( false, $xf_good, null, $meta );
check( 'ett manipulerat paket avvisas', $bad instanceof WP_Error && 'relativt_form_checksum' === $bad->code );
check( 'och den nedladdade filen raderas', [] === glob( sys_get_temp_dir() . '/xfpkg*' ) );

$GLOBALS['__downloaded'] = [];
$other = $u->verify_package( false, 'https://evil.example/x.zip', null, $meta );
check( 'ett paket som inte är releasens avvisas utan nedladdning', $other instanceof WP_Error && 'relativt_form_package' === $other->code && [] === $GLOBALS['__downloaded'] );

check( 'andra plugins uppdateringar lämnas orörda', false === $u->verify_package( false, 'https://evil.example/x.zip', null, [ 'plugin' => 'annat/annat.php' ] ) );
check( 'och uppdateringar utan plugin-uppgift likaså', false === $u->verify_package( false, 'https://evil.example/x.zip', null, [] ) );
check( 'har någon annan redan tagit över nedladdningen lämnas den', '/tmp/redan' === $u->verify_package( '/tmp/redan', $xf_good, null, $meta ) );

$GLOBALS['__release_response'] = xf_release_response( [ 'notes' => 'utan summa', 'digest' => '' ] );
$nosum = xf_updater()->verify_package( false, $xf_good, null, $meta );
check( 'utan kontrollsumma i releasen laddas inget ner', $nosum instanceof WP_Error && 'relativt_form_package' === $nosum->code );

$workflow = (string) file_get_contents( __DIR__ . '/../.github/workflows/release.yml' );
check( 'release.yml skriver zippens SHA-256 sist i release-texten', str_contains( $workflow, 'sha256sum' ) && str_contains( $workflow, 'SHA256: $SHA' ) );

echo "\nBefintliga formulär efter 1.14.0 (facit från 1.13.0)\n";

/*
 * Löftet för flerstegsstödet: ett formulär som inte slagit på det renderas
 * BYTE FÖR BYTE som i 1.13.0, och headless-definitionen är oförändrad.
 * Facit genererades av tests/render-snapshots.php mot 1.13.0-koden.
 */
require_once __DIR__ . '/render-snapshots.php';
$xf_facit = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/render-1.13.0.json' ), true );
$xf_now   = xf_render_snapshots();
check( 'facit finns och har alla fyra formulären', is_array( $xf_facit ) && 4 === count( $xf_facit ) );
foreach ( (array) $xf_facit as $name => $html ) {
	check( "{$name}: identisk med 1.13.0", ( $xf_now[ $name ] ?? null ) === $html );
}

echo "\nFlerstegsformulär (1.14.0)\n";

/** Ett flerstegsformulär: tre steg, det andra med stegvillkor. */
function xf_ms_form( array $over = [] ): array {
	return array_merge( xf_test_form(), [
		'xf_fields'           => [
			[ 'type' => 'text', 'key' => 'namn', 'label' => 'Namn', 'required' => 1 ],
			[ 'type' => 'buttons', 'key' => 'kundtyp', 'label' => 'Jag är', 'choices' => "foretag : Företag\nprivat : Privat", 'default' => 'foretag' ],
			[ 'type' => 'step', 'key' => 'steg_foretag', 'label' => 'Företaget', 'help' => 'Om er', 'cond_field' => 'kundtyp', 'cond_value' => 'foretag' ],
			[ 'type' => 'text', 'key' => 'foretag', 'label' => 'Företag', 'required' => 1 ],
			[ 'type' => 'email', 'key' => 'epost', 'label' => 'E-post', 'required' => 1 ],
			[ 'type' => 'confirm', 'key' => 'epost2', 'label' => 'E-post igen', 'confirm' => 'epost' ],
			[ 'type' => 'step', 'key' => 'steg_sist', 'label' => 'Sist' ],
			[ 'type' => 'textarea', 'key' => 'meddelande', 'label' => 'Meddelande' ],
		],
		'xf_rules'            => [],
		'xf_multistep'        => 1,
		'xf_step_first_title' => 'Om dig',
	], $over );
}

function xf_ms_render( array $form, array $presets = [] ): string {
	$GLOBALS['__form'] = $form;
	Relativt_Form::flush_fields_cache();
	return (string) call( Relativt_Form::instance(), 'render_form', [ 12, $presets, '' ] );
}

check( 'Nytt steg finns bland fälttyperna', isset( Relativt_Form::field_type_labels()['step'] ) );
check( 'och räknas som en statisk typ (tar inte emot svar)', in_array( 'step', ( new ReflectionClassConstant( Relativt_Form::class, 'STATIC_TYPES' ) )->getValue(), true ) );

// Indelningen.
$GLOBALS['__form'] = xf_ms_form();
Relativt_Form::flush_fields_cache();
$xf_steps = $engine->split_steps( 12, $engine->get_fields( 12 ) );
check( 'tre steg', 3 === count( $xf_steps ) );
check( 'steg 1 får rubriken från inställningen', 'Om dig' === $xf_steps[0]['title'] );
check( 'steg 2 får rubrik, ingress och villkor från sin rad', 'Företaget' === $xf_steps[1]['title'] && 'Om er' === $xf_steps[1]['help'] && 'kundtyp' === $xf_steps[1]['cond_field'] && 'foretag' === $xf_steps[1]['cond_value'] );
check( 'stegraden ingår inte i stegets fält', [ 'foretag', 'epost', 'epost2' ] === array_column( $xf_steps[1]['fields'], 'key' ) );
check( 'är ett flerstegsformulär', $engine->is_multistep( 12 ) );

$GLOBALS['__form'] = xf_ms_form( [ 'xf_fields' => [
	[ 'type' => 'step', 'key' => 's1', 'label' => 'Först' ],
	[ 'type' => 'text', 'key' => 'a', 'label' => 'A' ],
	[ 'type' => 'step', 'key' => 's2', 'label' => 'Tomt' ],
	[ 'type' => 'step', 'key' => 's3', 'label' => 'Andra' ],
	[ 'type' => 'text', 'key' => 'b', 'label' => 'B' ],
	[ 'type' => 'step', 'key' => 's4', 'label' => 'Sist utan fält' ],
] ] );
Relativt_Form::flush_fields_cache();
$xf_steps = $engine->split_steps( 12, $engine->get_fields( 12 ) );
check( 'tomma steg tas bort (stegrad först, två i rad, sist)', [ 'Först', 'Andra' ] === array_column( $xf_steps, 'title' ) );

$GLOBALS['__form'] = xf_ms_form( [ 'xf_multistep' => 0 ] );
Relativt_Form::flush_fields_cache();
check( 'reglaget av: inte flerstegs, trots stegrader', ! $engine->is_multistep( 12 ) );
$GLOBALS['__form'] = xf_ms_form( [ 'xf_fields' => [ [ 'type' => 'text', 'key' => 'a', 'label' => 'A' ], [ 'type' => 'step', 'key' => 's', 'label' => 'S' ] ] ] );
Relativt_Form::flush_fields_cache();
check( 'reglaget på men bara ett steg: inte flerstegs', ! $engine->is_multistep( 12 ) );
$GLOBALS['__form'] = xf_ms_form( [ 'xf_multistep' => null ] );
Relativt_Form::flush_fields_cache();
check( 'formulär sparade före 1.14.0 (inget värde alls): inte flerstegs', ! $engine->is_multistep( 12 ) );

// Renderingen.
$html = xf_ms_render( xf_ms_form() );
check( 'roten får xf-multistep, animationsklass och is-first-step', str_contains( $html, 'class="relativt-form xf-multistep xf-anim-slide is-first-step"' ) );
check( 'antalet steg som data-attribut', str_contains( $html, 'data-xf-steps="3"' ) );
check( 'tre stegbehållare, bara den första aktiv', 3 === substr_count( $html, 'data-xf-step="' ) && 1 === substr_count( $html, 'class="xf-step is-active"' ) );
check( 'indikatorn: text och stapel', str_contains( $html, '>Steg 1 av 3</p>' ) && str_contains( $html, 'class="xf-progress-fill" style="width: 33.333%"' ) );
check( 'indikatorns text är en aria-live-region med mall', str_contains( $html, 'data-xf-template="Steg {current} av {total}" aria-live="polite"' ) );
check( 'stegrubriken namnger gruppen', (bool) preg_match( '/role="group" tabindex="-1" aria-labelledby="(xf-12-\d+-step-1)".*?<p class="xf-step-title" id="\1">Företaget<\/p>/s', $html ) );
check( 'ingressen ritas under rubriken', str_contains( $html, '<p class="xf-step-help">Om er</p>' ) );
check( 'stegvillkoret skrivs som data-attribut', str_contains( $html, 'data-xf-step-cond-field="kundtyp" data-xf-step-cond-value="foretag"' ) );
check( 'stegraden blir inget fält', ! str_contains( $html, 'data-xf-key="steg_foretag"' ) );
check( 'alla fält ritas, i sina steg', str_contains( $html, 'data-xf-key="foretag"' ) && str_contains( $html, 'data-xf-key="meddelande"' ) );
check( 'Tillbaka och Nästa före skicka-knappen', (bool) preg_match( '/data-xf-prev>.*data-xf-next>.*class="xf-submit/s', $html ) );
check( 'stegknapparna är type="button"', 2 === substr_count( $html, '<button type="button" class="xf-step-btn' ) );
check( 'standardtexterna', str_contains( $html, '<span class="xf-step-btn-text">Nästa</span>' ) && str_contains( $html, '<span class="xf-step-btn-text">Tillbaka</span>' ) );
check( 'Nästa: text, sedan standardpilen', str_contains( $html, 'Nästa</span><span class="xf-step-btn-icon" aria-hidden="true">' . Relativt_Form_Icons::svg( 'standard' ) ) );
check( 'Tillbaka: spegelvänd pil, sedan text', str_contains( $html, Relativt_Form_Icons::svg( 'standard-left' ) . '</span><span class="xf-step-btn-text">Tillbaka' ) );

$html = xf_ms_render( xf_ms_form( [
	'xf_step_next_text' => 'Fortsätt', 'xf_step_prev_text' => 'Bakåt',
	'xf_step_next_icon' => 'send', 'xf_step_prev_icon' => 'none',
	'xf_step_indicator' => 'text', 'xf_step_animation' => 'fade',
] ) );
check( 'egna knapptexter', str_contains( $html, '>Fortsätt</span>' ) && str_contains( $html, '>Bakåt</span>' ) );
check( 'egen ikon på Nästa', str_contains( $html, Relativt_Form_Icons::svg( 'send' ) ) );
check( 'Ingen ikon på Tillbaka', (bool) preg_match( '/<button type="button" class="xf-step-btn xf-prev" data-xf-prev><span class="xf-step-btn-text">Bakåt<\/span><\/button>/', $html ) );
check( 'bara text: ingen stapel', ! str_contains( $html, 'xf-progress-bar' ) && str_contains( $html, 'xf-progress--text' ) );
check( 'tona-animationen', str_contains( $html, 'xf-anim-fade' ) );

$html = xf_ms_render( xf_ms_form( [ 'xf_step_indicator' => 'none', 'xf_step_animation' => '"><script>', 'xf_step_next_icon' => 'finns-inte' ] ) );
check( 'ingen indikator: texten finns kvar, dold för seende', str_contains( $html, 'class="xf-progress-text xf-sr-only"' ) );
check( 'okänd animation ger förvalet', str_contains( $html, 'xf-anim-slide' ) && ! str_contains( $html, '<script>' ) );
check( 'okänd ikon ger standardpilen', str_contains( $html, 'Nästa</span><span class="xf-step-btn-icon" aria-hidden="true">' . Relativt_Form_Icons::svg( 'standard' ) ) );

$GLOBALS['__form'] = xf_ms_form( [ 'xf_step_first_title' => '' ] );
$html = xf_ms_render( $GLOBALS['__form'] );
check( 'steg utan rubrik namnges av räknaren', (bool) preg_match( '/data-xf-step="0" role="group" tabindex="-1" aria-label="Steg 1 av 3"><div class="xf-grid">/', $html ) );

// Filtren.
add_filter( 'relativt_form_submit_class', static fn() => 'btn' );
add_filter( 'relativt_form_submit_text_class', static fn() => 'ct-text-block' );
add_filter( 'relativt_form_step_counter', static fn() => '{current}/{total}' );
$html = xf_ms_render( xf_ms_form() );
check( 'Nästa ärver skicka-knappens temaklasser', str_contains( $html, 'class="xf-step-btn xf-next btn" data-xf-next' ) && str_contains( $html, 'class="xf-step-btn-text ct-text-block">Nästa' ) );
check( 'Tillbaka gör det inte', str_contains( $html, 'class="xf-step-btn xf-prev" data-xf-prev' ) );
check( 'räknarens mall kan filtreras', str_contains( $html, '>1/3</p>' ) && str_contains( $html, 'data-xf-template="{current}/{total}"' ) );
add_filter( 'relativt_form_step_button_class', static fn( $c, $id, $dir ) => 'prev' === $dir ? 'btn-ghost' : $c, 10, 3 );
add_filter( 'relativt_form_step_icon', static fn( $svg, $id, $dir ) => 'prev' === $dir ? '' : $svg, 10, 3 );
$html = xf_ms_render( xf_ms_form() );
check( 'stegknapparna kan få egna klasser per riktning', str_contains( $html, 'class="xf-step-btn xf-prev btn-ghost"' ) && str_contains( $html, 'class="xf-step-btn xf-next btn"' ) );
check( 'och ikonen kan filtreras bort per riktning', str_contains( $html, 'data-xf-prev><span class="xf-step-btn-text">' ) );
foreach ( [ 'relativt_form_submit_class', 'relativt_form_submit_text_class', 'relativt_form_step_counter', 'relativt_form_step_button_class', 'relativt_form_step_icon' ] as $xf_hook ) {
	remove_all_filters( $xf_hook );
}

// Samtycke och Turnstile.
$GLOBALS['__options']['relativt_form_turnstile'] = [ 'site_key' => '1x00000000000000000000AA', 'secret' => 'hemlig' ];
$html = xf_ms_render( xf_ms_form( [ 'xf_turnstile' => 1, 'xf_consent_box' => 1 ] ) );
check( 'Turnstile renderas uppskjutet (utan cf-turnstile) i flerstegsformulär', str_contains( $html, 'class="xf-turnstile" data-sitekey="1x00000000000000000000AA" data-xf-turnstile data-xf-turnstile-defer' ) );
check( 'samtyckesrutan finns kvar (CSS visar den i sista steget)', str_contains( $html, 'xf-type-consent' ) );
$html = xf_ms_render( xf_ms_form( [ 'xf_turnstile' => 1, 'xf_multistep' => 0 ] ) );
check( 'utan flerstegsläge är Turnstile som förut', str_contains( $html, 'class="xf-turnstile cf-turnstile" data-sitekey="1x00000000000000000000AA" data-xf-turnstile>' ) );
$GLOBALS['__options'] = [];

// Reglaget av: stegraderna blir rubriker.
$html = xf_ms_render( xf_ms_form( [ 'xf_multistep' => 0 ] ) );
check( 'reglaget av: ingen stegmarkup', ! str_contains( $html, 'xf-multistep' ) && ! str_contains( $html, 'xf-step' ) && ! str_contains( $html, 'xf-progress' ) );
check( 'stegraden ritas som en rubrik med ingress', str_contains( $html, 'class="xf-field xf-field--full xf-type-heading" data-xf-key="steg_foretag"' ) && str_contains( $html, '<p class="xf-heading">Företaget</p><p class="xf-help">Om er</p>' ) );
check( 'och dess villkor gäller rubriken, som för en vanlig rubrik', str_contains( $html, 'data-xf-key="steg_foretag" data-xf-cond-field="kundtyp"' ) );

// Servervalideringen.
$GLOBALS['__form'] = xf_ms_form();
Relativt_Form::flush_fields_cache();
$r = $engine->validate( 12, [ 'namn' => 'Anna', 'kundtyp' => 'privat' ] );
check( 'överhoppat steg: dess obligatoriska fält krävs inte', ! isset( $r['errors']['foretag'] ) && ! isset( $r['errors']['epost'] ) );
check( 'och dess värden sparas inte', null === value_of( $r['values'], 'foretag' ) );
$r = $engine->validate( 12, [ 'namn' => 'Anna', 'kundtyp' => 'privat', 'foretag' => 'Smuggel AB', 'epost' => 'a@b.se', 'epost2' => 'fel@b.se' ] );
check( 'inte ens om de skickas med', null === value_of( $r['values'], 'foretag' ) && ! isset( $r['errors']['epost2'] ) );
$r = $engine->validate( 12, [ 'namn' => 'Anna', 'kundtyp' => 'foretag' ] );
check( 'öppet steg: dess obligatoriska fält krävs', isset( $r['errors']['foretag'] ) && isset( $r['errors']['epost'] ) );
// Villkoret skrivet med etiketten ("Företag") i stället för värdet, som kunden ofta gör.
$GLOBALS['__form']['xf_fields'][2]['cond_value'] = 'Företag';
Relativt_Form::flush_fields_cache();
$r = $engine->validate( 12, [ 'namn' => 'Anna', 'kundtyp' => 'foretag', 'foretag' => 'Exempel AB', 'epost' => 'a@b.se', 'epost2' => 'fel@b.se' ] );
check( 'stegvillkoret matchar etiketten också', 'Exempel AB' === value_of( $r['values'], 'foretag' ) );
check( 'bekräftelsen i ett öppet steg kontrolleras', isset( $r['errors']['epost2'] ) );
check( 'fält efter steget påverkas inte', ! isset( $r['errors']['meddelande'] ) );

$GLOBALS['__form'] = xf_ms_form( [ 'xf_multistep' => 0 ] );
Relativt_Form::flush_fields_cache();
$r = $engine->validate( 12, [ 'namn' => 'Anna', 'kundtyp' => 'privat' ] );
check( 'reglaget av: stegradens villkor styr inga fält', isset( $r['errors']['foretag'] ) );

// Hela inskicket, rakt igenom.
$GLOBALS['__form']      = xf_ms_form();
$GLOBALS['__transients'] = [];
$GLOBALS['__mail']       = [];
Relativt_Form::flush_fields_cache();
$res = $engine->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => [ 'namn' => 'Anna', 'kundtyp' => 'privat', 'meddelande' => 'Hej' ] ] ) ) );
check( 'inskick som hoppat över ett steg går igenom', 200 === $res->status && ! empty( $res->data['ok'] ), (string) wp_json_encode( $res->data ) );
check( 'stegraderna syns inte i mailet', ! str_contains( (string) ( end( $GLOBALS['__mail'] )['body'] ?? '' ), 'Företaget' ) );

// Headless.
$GLOBALS['__form'] = xf_ms_form();
Relativt_Form::flush_fields_cache();
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'REST: flerstegsformulär har en multistep-nyckel', is_array( $def['multistep'] ?? null ) );
check( 'med texter, ikoner, indikator och animation', [ 'first_title' => 'Om dig', 'indicator' => 'bar', 'animation' => 'slide', 'counter' => 'Steg {current} av {total}', 'next' => 'Nästa', 'prev' => 'Tillbaka', 'next_icon' => 'standard', 'prev_icon' => 'standard-left' ] === $def['multistep'] );
check( 'och stegraderna som typen step bland fälten', [ 'steg_foretag', 'steg_sist' ] === array_values( array_column( array_filter( $def['fields'], static fn( $f ) => 'step' === $f['type'] ), 'key' ) ) );
$GLOBALS['__form'] = xf_ms_form( [ 'xf_multistep' => 0 ] );
Relativt_Form::flush_fields_cache();
$def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( 'REST, reglaget av: ingen multistep-nyckel', ! array_key_exists( 'multistep', $def ) );
check( 'och stegraderna som rubriker – en äldre frontend ser aldrig typen step', ! in_array( 'step', array_column( $def['fields'], 'type' ), true ) && 'heading' === ( $def['fields'][2]['type'] ?? '' ) );

// Admin-notiserna.
$GLOBALS['__form'] = xf_ms_form();
Relativt_Form::flush_fields_cache();
check( 'notis: ett korrekt flerstegsformulär ger ingen', [] === $engine->multistep_issues( 12 ) );
$GLOBALS['__form'] = xf_ms_form( [ 'xf_fields' => [ [ 'type' => 'text', 'key' => 'a', 'label' => 'A' ] ] ] );
Relativt_Form::flush_fields_cache();
$xf_issues = $engine->multistep_issues( 12 );
check( 'notis: påslaget utan två steg varnar', 1 === count( $xf_issues ) && 'warning' === $xf_issues[0]['level'] && str_contains( $xf_issues[0]['text'], 'ger inte två steg' ) );
$GLOBALS['__form'] = xf_ms_form( [ 'xf_multistep' => 0 ] );
Relativt_Form::flush_fields_cache();
$xf_issues = $engine->multistep_issues( 12 );
check( 'notis: stegrader med reglaget av informerar', 1 === count( $xf_issues ) && 'info' === $xf_issues[0]['level'] && str_contains( $xf_issues[0]['text'], 'visas som rubriker' ) );
$GLOBALS['__form'] = xf_ms_form();
$GLOBALS['__form']['xf_fields'][2]['cond_field'] = 'meddelande';
Relativt_Form::flush_fields_cache();
$xf_issues = $engine->multistep_issues( 12 );
check( 'notis: ett steg som styrs av ett senare fält varnar', 1 === count( $xf_issues ) && str_contains( $xf_issues[0]['text'], 'Steg 2 ("Företaget") styrs av fältet "meddelande"' ) );

$GLOBALS['__can']    = true;
$GLOBALS['__screen'] = (object) [ 'base' => 'post', 'post_type' => 'relativt_form' ];
$_GET['post']        = 12;
ob_start();
$engine->multistep_notice();
check( 'notisen skrivs ut på formulärets redigeringsskärm', str_contains( (string) ob_get_clean(), 'notice-warning' ) );
$GLOBALS['__screen'] = (object) [ 'base' => 'edit', 'post_type' => 'relativt_form' ];
ob_start();
$engine->multistep_notice();
check( 'men inte i formulärlistan', '' === (string) ob_get_clean() );
unset( $_GET['post'], $GLOBALS['__screen'] );
$GLOBALS['__can'] = false;
check( 'notisen hängs på admin_notices', in_array( 'multistep_notice', hooked_methods( 'admin_notices' ), true ) );

// Byggaren.
$GLOBALS['__field_groups'] = [];
$engine->register_fields();
$xf_settings = array_column( $GLOBALS['__field_groups']['group_xf_settings']['fields'] ?? [], null, 'name' );
check( 'reglaget finns och är av som standard', 0 === ( $xf_settings['xf_multistep']['default_value'] ?? null ) && 'true_false' === ( $xf_settings['xf_multistep']['type'] ?? '' ) );
$xf_dependent = [ 'xf_step_first_title', 'xf_step_indicator', 'xf_step_animation', 'xf_step_next_text', 'xf_step_prev_text', 'xf_step_next_icon', 'xf_step_prev_icon' ];
check( 'alla steginställningar syns bara när reglaget är på', [] === array_filter( $xf_dependent, static fn( $n ) => ( $xf_settings[ $n ]['conditional_logic'][0][0]['field'] ?? '' ) !== 'field_xf_multistep' ) );
check( 'ikonväljarna har hela ikonbiblioteket', array_keys( $xf_settings['xf_step_next_icon']['choices'] ?? [] ) === Relativt_Form_Icons::keys() && array_keys( $xf_settings['xf_step_prev_icon']['choices'] ?? [] ) === Relativt_Form_Icons::keys() );
check( 'Tillbaka har spegelvänd pil som förval', 'standard-left' === ( $xf_settings['xf_step_prev_icon']['default_value'] ?? '' ) );
check( 'stegförklaringen visas bara för typen Nytt steg', 'step' === ( sub_field_def( 'field_xf_f_step_note' )['conditional_logic'][0][0]['value'] ?? '' ) );
check( 'Bredd döljs för stegrader', 'step' === ( sub_field_def( 'field_xf_f_width' )['conditional_logic'][0][0]['value'] ?? '' ) );
$xf_icon_css = Relativt_Form_Icons::picker_css( Relativt_Form::NEXT_ICON_FIELD_KEY );
check( 'ikonväljarens CSS riktas mot Nästa-väljaren', str_contains( $xf_icon_css, '[data-key="field_xf_step_next_icon"]' ) && str_contains( $xf_icon_css, 'input[value="standard-left"]' ) );

// Ikonerna.
check( 'spegelvänd standardpil är en giltig nyckel', 'standard-left' === Relativt_Form_Icons::normalize( 'standard-left' ) );
check( 'och speglas med en transform på <g>', str_contains( Relativt_Form_Icons::svg( 'standard-left' ), '<g transform="matrix(-1 0 0 1 960 0)">' ) );
foreach ( [ 'arrow-left', 'chevron-left', 'chevrons-left', 'circle-arrow-left' ] as $xf_icon ) {
	check( "ikonen {$xf_icon} finns", $xf_icon === Relativt_Form_Icons::normalize( $xf_icon ) );
}

// Export och import.
$GLOBALS['__form'] = xf_ms_form( [ 'xf_step_next_icon' => 'send', 'xf_step_indicator' => 'text' ] );
$payload = $port->build_payload( 12 );
foreach ( [ 'xf_multistep', 'xf_step_first_title', 'xf_step_indicator', 'xf_step_animation', 'xf_step_next_text', 'xf_step_prev_text', 'xf_step_next_icon', 'xf_step_prev_icon' ] as $xf_name ) {
	check( "{$xf_name} följer med i exporten", array_key_exists( $xf_name, $payload['settings'] ) );
}
check( 'stegraderna följer med som typen step', 'step' === ( $payload['settings']['xf_fields'][2]['type'] ?? '' ) );
check( 'och typen step överlever importens vitlista', 'step' === $clean->invoke( $port, 'step', 'type' ) );
check( 'ikonvalet saneras som nyckel vid import', 'send' === $clean->invoke( $port, 'Send!', 'key' ) );

$GLOBALS['__form'] = xf_test_form();
Relativt_Form::flush_fields_cache();

echo "\nFlerspråkiga sajter (1.15.0): utan Polylang\n";

/*
 * Kravet: en sajt utan Polylang ska bete sig exakt som i 1.14.0 – samma
 * markup, samma texter, samma REST-svar. Facit genererades av
 * tests/i18n-snapshots.php mot 1.14.0-koden, innan språkstödet fanns.
 * Det enda som får skilja är nyckeln lang i konfigurationen till skriptet.
 */
require_once __DIR__ . '/i18n-snapshots.php';
$xf_i18n_facit = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/i18n-1.14.0.json' ), true );

/**
 * Jämför utdata med facit, nyckel för nyckel.
 *
 * $strict_config: konfigurationen ska vara facit plus lang och ingenting
 * annat. Det går bara att kräva i en ren process – längre upp i den här
 * filen har testerna av samtyckesverktygen definierat konstanter som lägger
 * till egna nycklar för resten av körningen.
 */
function xf_i18n_compare( array $facit, array $now, string $suffix, bool $strict_config ): void {
	check( "samma uppsättning utdata som i facit{$suffix}", array_keys( $now ) === array_keys( $facit ) );
	foreach ( $facit as $name => $expected ) {
		$actual = $now[ $name ] ?? null;
		if ( 'config' === $name ) {
			$extra = array_keys( array_diff_key( (array) $actual, $expected ) );
			check( "config: nycklarna från 1.14.0 är oförändrade{$suffix}", array_intersect_key( (array) $actual, $expected ) === $expected );
			check( "config: sidans språk har tillkommit{$suffix}", 'sv_SE' === ( $actual['lang'] ?? null ) );
			if ( $strict_config ) {
				check( "config: lang är den enda nya nyckeln{$suffix}", [ 'lang' ] === $extra, implode( ', ', $extra ) );
			}
			continue;
		}
		check( "{$name}: identisk med 1.14.0{$suffix}", $actual === $expected );
	}
}

check( 'facit finns och täcker texter, markup och REST-svar', is_array( $xf_i18n_facit ) && count( $xf_i18n_facit ) >= 24 );
check( 'Polylang finns inte i processen än', ! function_exists( 'pll__' ) && ! Relativt_Form_I18n::has_polylang() );

/*
 * I en ren process, som på en sajt: bara pluginet, inget annat laddat.
 *
 * display_errors=stderr: skriptets utdata är JSON, och en enda varning på
 * stdout gör den oläslig. Så föll alla jämförelser nedan på PHP 8.5, där
 * setAccessible() varnar – koden var rätt, det var testet som inte gick
 * att läsa. Varningar syns fortfarande i terminalen, och skulle utdata
 * ändå inte gå att tolka säger testet varför.
 */
$xf_clean_raw = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( __DIR__ . '/i18n-snapshots.php' ) );
$xf_clean     = json_decode( $xf_clean_raw, true );
check( 'facit-skriptet går att köra för sig', is_array( $xf_clean ), 'utdata är inte JSON, börjar med: ' . substr( trim( $xf_clean_raw ), 0, 160 ) );
xf_i18n_compare( (array) $xf_i18n_facit, (array) $xf_clean, ' (ren process)', true );

// Och här, efter allt som testerna ovan lämnat efter sig.
xf_i18n_compare( (array) $xf_i18n_facit, xf_i18n_snapshots(), '', false );

/** Nollställer allt ett inskick lämnar efter sig, och språkloggen. */
function xf_i18n_reset( ?array $form = null, array $options = [] ): void {
	$GLOBALS['__form']         = $form ?? xf_test_form();
	$GLOBALS['__options']      = $options;
	$GLOBALS['__transients']   = [];
	$GLOBALS['__mail']         = [];
	$GLOBALS['__posts']        = [];
	$GLOBALS['__locale_log']   = [];
	$GLOBALS['__locale_stack'] = [];
	$_SERVER['REMOTE_ADDR']    = '203.0.113.50';
	remove_all_filters( 'relativt_form_messages' );
	remove_all_filters( 'relativt_form_values' );
	remove_all_filters( 'relativt_form_mail_body' );
	remove_all_filters( 'relativt_form_errors' );
	remove_all_filters( 'relativt_form_submitted' );
	remove_all_filters( 'relativt_form_step_counter' );
	Relativt_Form::flush_fields_cache();
	Relativt_Form_I18n::raw_settings( true );
}
function xf_i18n_submit( array $extra = [] ) {
	return Relativt_Form::instance()->rest_submit( new WP_REST_Request( xf_submit_body( $extra ) ) );
}

// Språkparametern valideras. Utan Polylang måste den se ut som en locale.
foreach ( [ 'sv_SE', 'en_GB', 'sv', 'de_DE_formal', 'pt_PT_ao90', 'es_419', 'ary' ] as $xf_ok ) {
	check( "språkuppgiften {$xf_ok} godtas", $xf_ok === Relativt_Form_I18n::validate( $xf_ok ) );
}
$xf_bad = [
	'tom sträng'          => '',
	'bindestreck'         => 'sv-SE',
	'versaler först'      => 'SV_se',
	'sökväg'              => '../../wp-config',
	'markup'              => '<script>',
	'citattecken'         => 'sv_SE"',
	'radbrytning'         => "sv_SE\nX",
	'för långt'           => 'sv_SE_' . str_repeat( 'a', 30 ),
	'siffra'              => 12,
	'lista'               => [ 'sv_SE' ],
	'null'                => null,
	'sant'                => true,
];
foreach ( $xf_bad as $xf_why => $xf_value ) {
	check( "språkuppgift avvisas: {$xf_why}", '' === Relativt_Form_I18n::validate( $xf_value ) );
}
check( 'blanktecken runt värdet tas bort', 'sv_SE' === Relativt_Form_I18n::validate( ' sv_SE ' ) );

// Ogiltigt eller saknat värde: samma svar som i dag, och ingen växling.
xf_i18n_reset();
$xf_plain = xf_i18n_submit( [ 'nonce' => 'fel' ] );
foreach ( [ 'okänt format' => 'sv-SE', 'skräp' => '"><script>', 'lista' => [ 'en_GB' ], 'tomt' => '' ] as $xf_why => $xf_value ) {
	$GLOBALS['__locale_log'] = [];
	$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => $xf_value ] );
	check( "lang ({$xf_why}) ignoreras: samma svar som utan", $res->data === $xf_plain->data && $res->status === $xf_plain->status );
	check( "lang ({$xf_why}) växlar inget språk", [] === $GLOBALS['__locale_log'] && 0 === Relativt_Form_I18n::depth() );
}

// Sajtens eget språk: giltigt, men ingen växling behövs.
$GLOBALS['__locale_log'] = [];
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'sv_SE' ] );
check( 'sajtens eget språk ger samma svar och ingen växling', $res->data === $xf_plain->data && [] === $GLOBALS['__locale_log'] );

// Ett språk som inte är installerat: WordPress vägrar växla, svaret är som förut.
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'fi' ] );
check( 'ett språk utan språkfiler ger samma svar', $res->data === $xf_plain->data && [] === $GLOBALS['__locale_log'] && 'sv_SE' === get_locale() );

// Ett installerat språk: växla före texterna, återställ efteråt.
$GLOBALS['__locale_log'] = [];
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'en_GB' ] );
check( 'ett installerat språk växlas och återställs', [ 'switch:en_GB', 'restore:sv_SE' ] === $GLOBALS['__locale_log'], implode( ',', $GLOBALS['__locale_log'] ) );
check( 'språket är återställt efter anropet', 'sv_SE' === get_locale() && 0 === Relativt_Form_I18n::depth() );
check( 'utan översättningar är texten densamma', $res->data === $xf_plain->data );

// Filtret får språk och formulär-id.
xf_i18n_reset();
$xf_seen = [];
add_filter( 'relativt_form_messages', static function ( $m, $lang, $form_id ) use ( &$xf_seen ) {
	$xf_seen[] = [ $lang, $form_id, func_num_args() ];
	return 'en_GB' === $lang ? array_merge( $m, [ 'nonce' => 'The session has expired.', 'required' => 'This field is required.' ] ) : $m;
}, 10, 3 );
$xf_config = xf_read_config();
check( 'filtret får språket och 0 som formulär-id för sidans gemensamma texter', [ 'sv_SE', 0, 3 ] === ( $xf_seen[0] ?? null ) );
check( 'konfigurationen bär sidans språk', 'sv_SE' === ( $xf_config['lang'] ?? '' ) );
$xf_seen = [];
$res     = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'en_GB' ] );
check( 'filtret får språket ur anropet och formulärets id', [ 'en_GB', 12, 3 ] === ( $xf_seen[0] ?? null ), json_encode( $xf_seen[0] ?? null ) );
check( 'ett filter kan översätta efter språk utan Polylang', 'The session has expired.' === ( $res->data['message'] ?? '' ) );
$res = xf_i18n_submit( [ 'nonce' => 'fel' ] );
check( 'samma filter utan lang: svenska som förut', $xf_plain->data === $res->data );
$res = xf_i18n_submit( [ 'lang' => 'en_GB', 'fields' => [ 'jagar' => 'foretag' ] ] );
check( 'valideringsfelen följer språket', 'This field is required.' === ( $res->data['errors']['namn'] ?? '' ) );
$xf_seen = [];
$engine->rest_form( new WP_REST_Request( [ 'id' => 12, 'lang' => 'en_GB' ] ) );
check( 'headless-definitionen tar emot ?lang= och ger filtret formulärets id', [ 'en_GB', 12, 3 ] === ( $xf_seen[0] ?? null ) );

// Ett filter skrivet före 1.15.0, med ett argument, fungerar oförändrat.
xf_i18n_reset();
$xf_argc = null;
add_filter( 'relativt_form_messages', static function ( $m ) use ( &$xf_argc ) {
	$xf_argc = func_num_args();
	return array_merge( $m, [ 'required' => 'Obligatoriskt.' ] );
} );
check( 'ett filter med ett argument byter fortfarande ut texten', 'Obligatoriskt.' === $engine->messages()['required'] && 'Obligatoriskt.' === $engine->messages( 12 )['required'] );
check( 'och får exakt ett argument', 1 === $xf_argc );
$res = xf_i18n_submit( [ 'lang' => 'en_GB', 'fields' => [ 'jagar' => 'foretag' ] ] );
check( 'även i ett anrop med språk', 'Obligatoriskt.' === ( $res->data['errors']['namn'] ?? '' ) );

// Kastar något mitt i anropet återställs språket ändå.
xf_i18n_reset();
add_filter( 'relativt_form_messages', static function ( $m ) { throw new RuntimeException( 'trasigt filter' ); } );
$xf_thrown = false;
try {
	xf_i18n_submit( [ 'lang' => 'en_GB' ] );
} catch ( RuntimeException $e ) {
	$xf_thrown = true;
}
check( 'ett undantag i ett filter återställer ändå språket', $xf_thrown && 'sv_SE' === get_locale() && 0 === Relativt_Form_I18n::depth() );

// Lagring och notismail sker på sajtens språk – mailet går till mottagaren.
xf_i18n_reset();
$xf_phase = [];
add_filter( 'relativt_form_messages', static function ( $m ) use ( &$xf_phase ) { $xf_phase['texter'] = get_locale(); return $m; } );
add_filter( 'relativt_form_errors', static function ( $e ) use ( &$xf_phase ) { $xf_phase['fel'] = get_locale(); return $e; } );
add_filter( 'relativt_form_values', static function ( $v ) use ( &$xf_phase ) { $xf_phase['varden'] = get_locale(); return $v; } );
add_filter( 'relativt_form_mail_body', static function ( $h ) use ( &$xf_phase ) { $xf_phase['mail'] = get_locale(); return $h; } );
add_action( 'relativt_form_submitted', static function () use ( &$xf_phase ) { $xf_phase['efter'] = get_locale(); } );
$res = xf_i18n_submit( [ 'lang' => 'en_GB' ] );
check( 'inskicket går igenom med språk', 200 === $res->status && true === ( $res->data['ok'] ?? false ) && 1 === count( $GLOBALS['__mail'] ) );
check( 'texter och valideringsfel tas fram på sidans språk', 'en_GB' === ( $xf_phase['texter'] ?? '' ) && 'en_GB' === ( $xf_phase['fel'] ?? '' ) );
check( 'lagring, mail och efterkrokar körs på sajtens språk', 'sv_SE' === ( $xf_phase['varden'] ?? '' ) && 'sv_SE' === ( $xf_phase['mail'] ?? '' ) && 'sv_SE' === ( $xf_phase['efter'] ?? '' ), json_encode( $xf_phase ) );

// /token: språket följer med, svaret och no-cache-headerna är desamma.
xf_i18n_reset();
$xf_token_plain = $engine->rest_token( new WP_REST_Request( [ 'form' => 12 ] ) );
$xf_token_lang  = $engine->rest_token( new WP_REST_Request( [ 'form' => 12, 'lang' => 'en_GB' ] ) );
check( '/token med lang svarar med samma nycklar', array_keys( $xf_token_lang->data ) === array_keys( $xf_token_plain->data ) );
check( '/token med lang behåller no-cache-headerna från 1.12.2', $xf_token_lang->get_headers() === Relativt_Form::NO_CACHE_HEADERS && $xf_token_plain->get_headers() === Relativt_Form::NO_CACHE_HEADERS );
check( '/token med lang för ett okänt formulär svarar 404 som förut', 'Okänt formulär.' === $engine->rest_token( new WP_REST_Request( [ 'form' => 999, 'lang' => 'en_GB' ] ) )->message && 'sv_SE' === get_locale() );

// Skriptet skickar språket i båda anropen.
$xf_js = (string) file_get_contents( __DIR__ . '/../assets/js/relativt-formular.js' );
check( 'skriptet läser språket ur konfigurationen', str_contains( $xf_js, 'CONFIG.lang' ) );
check( 'och skickar det med /token och /submit', str_contains( $xf_js, '&lang=${encodeURIComponent(LANG)}' ) && str_contains( $xf_js, '{ lang: LANG }' ) );

// Utan Polylang registreras ingenting, och inget går sönder.
Relativt_Form_I18n::register_strings();
check( 'registreringen hängs på init', in_array( 'register_strings', array_map( static fn( $e ) => is_array( $e['callback'] ) ? $e['callback'][1] : '', array_filter( $GLOBALS['__hooks'], static fn( $e ) => 'init' === $e['hook'] ) ), true ) );
check( 't() är en ren genomsläppning utan Polylang', 'Skicka' === Relativt_Form_I18n::t( 'Skicka' ) && '' === Relativt_Form_I18n::t( '' ) );

// wpml-config.xml pekar på de riktiga nycklarna.
$xf_xml      = simplexml_load_file( __DIR__ . '/../wpml-config.xml' );
$xf_option   = $xf_xml ? $xf_xml->xpath( 'admin-texts/key' ) : [];
$xf_xml_keys = [];
foreach ( $xf_option[0]->key ?? [] as $xf_node ) {
	$xf_xml_keys[] = (string) $xf_node['name'];
}
$xf_setting_fields = ( new ReflectionClassConstant( Relativt_Form_Settings::class, 'FIELDS' ) )->getValue();
check( 'wpml-config.xml är giltig XML med ett alternativ', false !== $xf_xml && 1 === count( $xf_option ) );
check( 'alternativet heter som i inställningsklassen', Relativt_Form_Settings::OPTION === (string) ( $xf_option[0]['name'] ?? '' ) );
check( 'nycklarna är desamma som registreras i Polylang', array_keys( Relativt_Form_I18n::SETTINGS_KEYS ) === $xf_xml_keys );
check( 'alla nycklarna finns bland standardvärdena', [] === array_diff( $xf_xml_keys, array_keys( $xf_setting_fields ) ) );
check( 'mottagare, avsändare och ämnesrad är inte översättningsbara', [] === array_intersect( [ 'xf_to', 'xf_from_name', 'xf_from_email', 'xf_subject' ], $xf_xml_keys ) );
$xf_build = (string) file_get_contents( __DIR__ . '/../build/build.php' );
check( 'språkfilen, wpml-config.xml och how-to:n följer med i zip-filen', str_contains( $xf_build, "'includes/class-relativt-form-i18n.php'" ) && str_contains( $xf_build, "'wpml-config.xml'" ) && str_contains( $xf_build, "'docs/flersprakiga-sajter.md'" ) );

// Versionen står på tre ställen, och release.yml kräver att de stämmer överens.
preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', (string) file_get_contents( __DIR__ . '/../relativt-formular.php' ), $xf_header );
preg_match( '/^Stable tag:\s*(\S+)/m', (string) file_get_contents( __DIR__ . '/../readme.txt' ), $xf_stable );
check( 'Version-headern, konstanten och Stable tag är alla 1.18.0', '1.18.0' === ( $xf_header[1] ?? '' ) && '1.18.0' === RELATIVT_FORM_VERSION && '1.18.0' === ( $xf_stable[1] ?? '' ) );

echo "\nFlerspråkiga sajter (1.15.0): med Polylang\n";

/*
 * Härifrån finns Polylangs funktioner i processen (se polylang-mock.php för
 * vad mocken efterliknar och var i Polylangs källkod det är läst).
 */
xf_i18n_reset();
require_once __DIR__ . '/polylang-mock.php';

check( 'Polylang upptäcks', Relativt_Form_I18n::has_polylang() );

// Polylang aktivt, men inget översatt och inget språk i anropen: allt som förut.
xf_pll_rest();
xf_i18n_compare( (array) $xf_i18n_facit, xf_i18n_snapshots(), ' (Polylang aktivt, inget översatt)', false );

// Valideringen sker mot sajtens språk.
xf_i18n_reset();
check( 'sajtens språkkoder godtas', 'en' === Relativt_Form_I18n::validate( 'en' ) && 'sv' === Relativt_Form_I18n::validate( 'sv' ) );
foreach ( [ 'en_GB' => 'locale i stället för kod', 'de' => 'okänt språk', 'EN' => 'fel skiftläge', 'en ' . "\n" . 'x' => 'radbrytning' ] as $xf_value => $xf_why ) {
	check( "med Polylang avvisas: {$xf_why}", '' === Relativt_Form_I18n::validate( $xf_value ) );
}

// Registreringen.
$xf_registered = static fn(): array => array_column( $GLOBALS['__pll']['registered'], null, 'string' );
$GLOBALS['__pll']['admin'] = false;
Relativt_Form_I18n::register_strings();
check( 'utanför wp-admin registreras ingenting', [] === $GLOBALS['__pll']['registered'] );
$GLOBALS['__pll']['admin'] = true;
Relativt_Form_I18n::register_strings();
$xf_reg = $xf_registered();
$xf_missing = array_diff( array_values( Relativt_Form::message_defaults() ), array_keys( $xf_reg ) );
check( 'alla texter i messages() registreras', [] === $xf_missing, implode( ' | ', $xf_missing ) );
check( 'stegräknarens mall registreras', isset( $xf_reg['Steg {current} av {total}'] ) );
foreach ( [ 'Skicka', 'Skickar…', 'Tack!', 'Något gick fel.', 'Nästa', 'Tillbaka', 'Okänt formulär.', 'Ogiltig begäran.' ] as $xf_text ) {
	check( "fallbacken \"{$xf_text}\" registreras", isset( $xf_reg[ $xf_text ] ) );
}
check( 'allt hamnar i gruppen Relativt Formulär', [ 'Relativt Formulär' ] === array_values( array_unique( array_column( $xf_reg, 'context' ) ) ) );
// 1.16.0: plus texterna som bara servern använder (choice_disabled).
check( 'texterna som bara servern använder registreras också (1.16.0)', [] === array_diff( array_values( Relativt_Form::server_message_defaults() ), array_keys( $xf_reg ) ) );
check( 'utan sparade standardvärden registreras inga sådana', count( $xf_reg ) === count( Relativt_Form::message_defaults() ) + 1 + count( Relativt_Form_I18n::FALLBACKS ) + count( Relativt_Form::server_message_defaults() ) );

$xf_site = [
	'relativt_form_defaults' => [
		'xf_to'           => 'info@exempel.se',
		'xf_from_name'    => 'Exempel AB',
		'xf_subject'      => 'Nytt meddelande',
		'xf_submit_text'  => 'Skicka förfrågan',
		'xf_sending_text' => 'Skickar förfrågan…',
		'xf_thanks_title' => 'Tack för din förfrågan!',
		'xf_thanks_text'  => 'Vi hör av oss inom en arbetsdag.',
		'xf_redirect'     => 'https://exempel.se/tack/',
		'xf_error_text'   => 'Det gick inte att skicka. Ring oss i stället.',
		'xf_consent'      => '<p>Läs vår <a href="/integritetspolicy/">integritetspolicy</a>.</p>',
	],
];
$GLOBALS['__pll']['registered'] = [];
xf_i18n_reset( null, $xf_site );
Relativt_Form_I18n::register_strings();
$xf_reg = $xf_registered();
check( 'sajtens besökartexter registreras', isset( $xf_reg['Skicka förfrågan'], $xf_reg['Tack för din förfrågan!'], $xf_reg['https://exempel.se/tack/'] ) );
check( 'tacktext, felmeddelande och samtyckestext är flerradiga', true === ( $xf_reg['Vi hör av oss inom en arbetsdag.']['multiline'] ?? null ) && true === ( $xf_reg['<p>Läs vår <a href="/integritetspolicy/">integritetspolicy</a>.</p>']['multiline'] ?? null ) && false === ( $xf_reg['Skicka förfrågan']['multiline'] ?? null ) );
check( 'mottagare, avsändare och ämnesrad registreras inte', ! isset( $xf_reg['info@exempel.se'] ) && ! isset( $xf_reg['Exempel AB'] ) && ! isset( $xf_reg['Nytt meddelande'] ) );

// Översättningarna som testerna nedan använder.
$GLOBALS['__pll']['translations']['en'] = [
	'Fyll i detta fält.'                                   => 'This field is required.',
	'Kontrollera e-postadressen.'                          => 'Please check the email address.',
	'Du behöver godkänna villkoren.'                       => 'You need to accept the terms.',
	'Sessionen har gått ut. Ladda om sidan och försök igen.' => 'The session has expired. Reload the page and try again.',
	'Det gick lite för snabbt. Vänta en sekund och försök igen.' => 'That was a little too fast. Wait a second and try again.',
	'Du har skickat flera meddelanden på kort tid. Vänta en stund och försök igen.' => 'You have sent several messages in a short time. Please wait a while and try again.',
	'Land och landsnummer'                                 => 'Country and dialling code',
	'Steg {current} av {total}'                            => 'Step {current} of {total}',
	'Skicka'                                               => 'Send',
	'Skickar…'                                             => 'Sending…',
	'Tack!'                                                => 'Thank you!',
	'Något gick fel.'                                      => 'Something went wrong.',
	'Nästa'                                                => 'Next',
	'Tillbaka'                                             => 'Back',
	'Okänt formulär.'                                      => 'Unknown form.',
	'Ogiltig begäran.'                                     => 'Invalid request.',
	'Skicka förfrågan'                                     => 'Send enquiry',
	'Tack för din förfrågan!'                              => 'Thanks for your enquiry!',
	'Vi hör av oss inom en arbetsdag.'                     => 'We will get back to you within one working day.',
	'https://exempel.se/tack/'                             => 'https://exempel.se/en/thank-you/',
	'Det gick inte att skicka. Ring oss i stället.'        => 'We could not send your message. Please call us instead.',
];

/** Formuläret utan egna texter – då syns fallbacks och standardvärden. */
function xf_i18n_bare( array $over = [] ): array {
	$form = xf_test_form();
	foreach ( [ 'xf_submit_text', 'xf_sending_text', 'xf_thanks_title', 'xf_thanks_text', 'xf_error_text', 'xf_consent' ] as $key ) {
		unset( $form[ $key ] );
	}
	return array_merge( $form, $over );
}
$xf_render = static fn(): string => (string) call( Relativt_Form::instance(), 'render_form', [ 12, [], '' ] );

// En engelsk sida på framsidan.
xf_i18n_reset( xf_i18n_bare() );
xf_pll_frontend( 'en' );
check( 'aktuellt språk är Polylangs språkkod', 'en' === Relativt_Form_I18n::current() );
check( 'messages() översätts av Polylang', 'This field is required.' === $engine->messages()['required'] );
check( 'en text utan översättning behåller svenskan', 'Kontrollera datumet.' === $engine->messages()['date'] );
$xf_config = xf_read_config();
check( 'konfigurationen bär språkkoden och de översatta texterna', 'en' === ( $xf_config['lang'] ?? '' ) && 'This field is required.' === ( $xf_config['messages']['required'] ?? '' ) );
$xf_html = $xf_render();
check( 'knappens fallback översätts', str_contains( $xf_html, 'data-xf-label="Send"' ) && str_contains( $xf_html, 'data-xf-sending="Sending…"' ) && str_contains( $xf_html, '<span class="xf-submit-text">Send</span>' ) );
check( 'tackrubrikens fallback översätts', str_contains( $xf_html, '<p class="xf-thanks-title">Thank you!</p>' ) );

xf_i18n_reset( xf_i18n_bare(), $xf_site );
$xf_html = $xf_render();
check( 'sajtens standardvärden översätts', str_contains( $xf_html, 'data-xf-label="Send enquiry"' ) && str_contains( $xf_html, '<p class="xf-thanks-title">Thanks for your enquiry!</p>' ) && str_contains( $xf_html, 'We will get back to you within one working day.' ) );
check( 'en standardtext utan översättning behåller originalet', str_contains( $xf_html, 'data-xf-sending="Skickar förfrågan…"' ) );

// Formulärets egna texter rörs aldrig – ett formulär per språk är modellen.
xf_i18n_reset( xf_i18n_bare( [ 'xf_submit_text' => 'Skicka', 'xf_thanks_title' => 'Tack!' ] ) );
$xf_html = $xf_render();
check( 'formulärets egna texter översätts inte', str_contains( $xf_html, 'data-xf-label="Skicka"' ) && str_contains( $xf_html, '<p class="xf-thanks-title">Tack!</p>' ) );

// Stegräknaren och stegknapparna.
xf_i18n_reset( xf_ms_form() );
$xf_html = $xf_render();
check( 'stegräknaren översätts, i texten och i mallen till JS', str_contains( $xf_html, 'data-xf-template="Step {current} of {total}"' ) && str_contains( $xf_html, '>Step 1 of 3</p>' ) );
check( 'Nästa och Tillbaka översätts', str_contains( $xf_html, '>Next</span>' ) && str_contains( $xf_html, '>Back</span>' ) );
check( 'landsväljarens etikett kommer ur de översatta texterna', 'Country and dialling code' === $engine->messages()['phone_country'] );

// Ordningen: Polylang först, filtret sist – filtret vinner.
$xf_input = null;
add_filter( 'relativt_form_messages', static function ( $m, $lang ) use ( &$xf_input ) {
	$xf_input = [ $m['required'], $lang ];
	return array_merge( $m, [ 'required' => 'Required (filter).' ] );
}, 10, 2 );
check( 'filtret får Polylangs översättning som utgångsvärde, och språkkoden', [ 'This field is required.', 'en' ] === ( $engine->messages() ? $xf_input : null ) );
check( 'och filtret vinner över Polylang', 'Required (filter).' === $engine->messages()['required'] );
add_filter( 'relativt_form_step_counter', static fn( $t ) => '[' . $t . ']' );
check( 'stegräknarens filter körs också efter Polylang', str_contains( $xf_render(), 'data-xf-template="[Step {current} of {total}]"' ) );

// En svensk sida: ingenting översätts.
xf_i18n_reset( xf_i18n_bare() );
xf_pll_frontend( 'sv' );
check( 'en svensk sida får svenska texter', 'Fyll i detta fält.' === $engine->messages()['required'] && 'sv' === ( xf_read_config()['lang'] ?? '' ) && str_contains( $xf_render(), 'data-xf-label="Skicka"' ) );

// REST: Polylang har INTE satt språket (äldre Polylang). Motorn växlar själv.
xf_i18n_reset();
xf_pll_rest();
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'en' ] );
check( '/submit med lang=en: spärrens fel på engelska', 'The session has expired. Reload the page and try again.' === ( $res->data['message'] ?? '' ) && 'nonce' === ( $res->data['code'] ?? '' ) );
check( 'WordPress språk växlades till språkets locale och återställdes', [ 'switch:en_GB', 'restore:sv_SE' ] === $GLOBALS['__locale_log'] );
check( 'Polylangs katalog laddades efter språkkod', in_array( 'en', PLL()->loads, true ) );
check( 'efteråt: inget aktuellt språk, ingen katalog, ingen pågående växling', null === PLL()->curlang && ! isset( $GLOBALS['l10n']['pll_string'] ) && 0 === Relativt_Form_I18n::depth() && 'sv_SE' === get_locale() );

xf_i18n_reset();
xf_pll_rest();
$xf_fast = time();
$res     = xf_i18n_submit( [ 'lang' => 'en', 'ts' => $xf_fast, 'sig' => call( $engine, 'sign', [ '12|' . $xf_fast ] ) ] );
check( 'toofast på engelska', 'That was a little too fast. Wait a second and try again.' === ( $res->data['message'] ?? '' ) && 425 === $res->status );
for ( $i = 0; $i < 5; $i++ ) {
	xf_i18n_submit( [ 'lang' => 'en' ] );
}
$res = xf_i18n_submit( [ 'lang' => 'en' ] );
check( 'rate på engelska', 429 === $res->status && 'You have sent several messages in a short time. Please wait a while and try again.' === ( $res->data['message'] ?? '' ) );
$GLOBALS['__transients'] = [];
$res = xf_i18n_submit( [ 'lang' => 'en', 'fields' => [ 'jagar' => 'foretag', 'epost' => 'inte-en-adress' ] ] );
check( 'valideringsfelen på engelska', 'This field is required.' === ( $res->data['errors']['namn'] ?? '' ) && 'Please check the email address.' === ( $res->data['errors']['epost'] ?? '' ) );
check( 'okänt formulär och ogiltig signatur på engelska', 'Unknown form.' === ( xf_i18n_submit( [ 'lang' => 'en', 'form' => 999 ] )->data['message'] ?? '' ) && 'Invalid request.' === ( xf_i18n_submit( [ 'lang' => 'en', 'sig' => 'fejkad' ] )->data['message'] ?? '' ) );

xf_i18n_reset( array_merge( xf_test_form(), [ 'xf_consent_box' => 1 ] ) );
xf_pll_rest();
check( 'samtyckesfelet på engelska', 'You need to accept the terms.' === ( xf_i18n_submit( [ 'lang' => 'en' ] )->data['errors']['xf_consent'] ?? '' ) );

// Samma flöde på svenska, och utan språk.
xf_i18n_reset();
xf_pll_rest();
$xf_sv   = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'sv' ] );
$xf_none = xf_i18n_submit( [ 'nonce' => 'fel' ] );
check( '/submit med lang=sv: svenska', 'Sessionen har gått ut. Ladda om sidan och försök igen.' === ( $xf_sv->data['message'] ?? '' ) );
check( '/submit utan lang: samma svar som i dag', $xf_none->data === $xf_plain->data );
foreach ( [ 'de' => 'okänt språk', 'en_GB' => 'locale i stället för kod', '<b>' => 'skräp' ] as $xf_value => $xf_why ) {
	$GLOBALS['__locale_log'] = [];
	PLL()->loads             = [];
	$res                     = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => $xf_value ] );
	check( "lang ({$xf_why}) ignoreras: svaret är som utan lang", $res->data === $xf_plain->data );
	check( "lang ({$xf_why}) rör varken WordPress språk eller Polylang", [] === $GLOBALS['__locale_log'] && [] === PLL()->loads && null === PLL()->curlang );
}

// REST: Polylang HAR satt språket från samma parameter (3.3+).
xf_i18n_reset();
xf_pll_rest( 'en' );
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'en' ] );
check( 'när Polylang redan satt språket: engelska', 'The session has expired. Reload the page and try again.' === ( $res->data['message'] ?? '' ) );
check( 'och Polylangs eget språk står kvar efter anropet', 'en' === pll_current_language() && 'en' === ( $GLOBALS['l10n']['pll_string']->slug ?? '' ) && 'sv_SE' === get_locale() );

// Lyckat inskick: tacktexterna på engelska, mailet på sajtens språk.
xf_i18n_reset( xf_i18n_bare(), $xf_site );
xf_pll_rest();
$xf_phase = [];
add_filter( 'relativt_form_mail_body', static function ( $h ) use ( &$xf_phase ) { $xf_phase = [ get_locale(), pll_current_language(), pll__( 'Skicka' ) ]; return $h; } );
$res = xf_i18n_submit( [ 'lang' => 'en' ] );
check( 'tackrutans texter ur standardvärdena översätts', 'Thanks for your enquiry!' === ( $res->data['title'] ?? '' ) && 'We will get back to you within one working day.' === ( $res->data['text'] ?? '' ) );
check( 'tack-sidans adress översätts', 'https://exempel.se/en/thank-you/' === ( $res->data['redirect'] ?? '' ) );
check( 'notismailet byggs på sajtens språk', [ 'sv_SE', false, 'Skicka' ] === $xf_phase, json_encode( $xf_phase ) );
$res = xf_i18n_submit( [ 'lang' => 'sv' ] );
check( 'samma inskick på svenska: svensk tack-sida', 'Tack för din förfrågan!' === ( $res->data['title'] ?? '' ) && 'https://exempel.se/tack/' === ( $res->data['redirect'] ?? '' ) );

xf_i18n_reset( xf_i18n_bare() );
xf_pll_rest();
$res = xf_i18n_submit( [ 'lang' => 'en', 'xf_website' => 'spam' ] );
check( 'honungsfällans fejkade svar följer också språket', 'Thank you!' === ( $res->data['title'] ?? '' ) && 0 === count( $GLOBALS['__mail'] ) );

// Varken lagring eller mail: felmeddelandet togs fram medan språket gällde.
xf_i18n_reset( xf_i18n_bare( [ 'xf_store' => 0, 'xf_to' => 'inte-en-adress', 'xf_rules' => [] ] ) );
xf_pll_rest();
$res = xf_i18n_submit( [ 'lang' => 'en' ] );
check( 'felet när inskicket inte kan tas emot är på engelska', 500 === $res->status && 'mail' === ( $res->data['code'] ?? '' ) && 'Something went wrong.' === ( $res->data['message'] ?? '' ), json_encode( $res->data, JSON_UNESCAPED_UNICODE ) );
$res = xf_i18n_submit();
check( 'och på svenska utan lang', 500 === $res->status && 'Något gick fel.' === ( $res->data['message'] ?? '' ) );

// Två språk som delar locale: språkkoden avgör, inte locale.
xf_i18n_reset();
$GLOBALS['__pll']['languages']          = [ 'sv' => 'sv_SE', 'en' => 'en_GB', 'ie' => 'en_GB' ];
$GLOBALS['__pll']['translations']['ie'] = [ 'Sessionen har gått ut. Ladda om sidan och försök igen.' => 'Your session has timed out.' ];
xf_pll_rest();
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'ie' ] );
check( 'språk med delad locale: rätt språks översättning', 'Your session has timed out.' === ( $res->data['message'] ?? '' ) );
$GLOBALS['__pll']['languages'] = [ 'sv' => 'sv_SE', 'en' => 'en_GB' ];

// Ett språk vars språkfiler saknas i WordPress: Polylangs texter kommer ändå.
xf_i18n_reset();
$GLOBALS['__pll']['languages']          = [ 'sv' => 'sv_SE', 'en' => 'en_GB', 'fi' => 'fi' ];
$GLOBALS['__pll']['translations']['fi'] = [ 'Sessionen har gått ut. Ladda om sidan och försök igen.' => 'Istunto on vanhentunut.' ];
xf_pll_rest();
$res = xf_i18n_submit( [ 'nonce' => 'fel', 'lang' => 'fi' ] );
check( 'utan språkfiler i WordPress översätts Polylangs texter ändå', 'Istunto on vanhentunut.' === ( $res->data['message'] ?? '' ) && [] === $GLOBALS['__locale_log'] );
check( 'och allt är återställt', null === PLL()->curlang && ! isset( $GLOBALS['l10n']['pll_string'] ) );
$GLOBALS['__pll']['languages'] = [ 'sv' => 'sv_SE', 'en' => 'en_GB' ];

// /form och /token.
xf_i18n_reset( xf_ms_form( [ 'xf_submit_text' => null, 'xf_thanks_title' => null ] ) );
xf_pll_rest();
$xf_def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12, 'lang' => 'en' ] ) );
check( '/form?lang=en: texter, meddelanden och stegräknare på engelska', 'Send' === $xf_def['texts']['submit'] && 'This field is required.' === $xf_def['messages']['required'] && 'Step {current} of {total}' === $xf_def['multistep']['counter'] && 'Next' === $xf_def['multistep']['next'] );
$xf_def = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
check( '/form utan lang: svenska som förut', 'Skicka' === $xf_def['texts']['submit'] && 'Fyll i detta fält.' === $xf_def['messages']['required'] && 'Steg {current} av {total}' === $xf_def['multistep']['counter'] );
check( '/form för ett okänt formulär på engelska', 'Unknown form.' === $engine->rest_form( new WP_REST_Request( [ 'id' => 999, 'lang' => 'en' ] ) )->message );
$xf_token = $engine->rest_token( new WP_REST_Request( [ 'form' => 12, 'lang' => 'en' ] ) );
check( '/token?lang=en: samma svar och samma no-cache-headers', [ 'nonce', 'ts', 'sig' ] === array_keys( $xf_token->data ) && $xf_token->get_headers() === Relativt_Form::NO_CACHE_HEADERS );
check( '/token för ett okänt formulär på engelska, annars svenska', 'Unknown form.' === $engine->rest_token( new WP_REST_Request( [ 'form' => 999, 'lang' => 'en' ] ) )->message && 'Okänt formulär.' === $engine->rest_token( new WP_REST_Request( [ 'form' => 999 ] ) )->message );
check( 'efter alla anrop: ingen pågående växling', 0 === Relativt_Form_I18n::depth() && 'sv_SE' === get_locale() && null === PLL()->curlang );

// Nästlade växlingar återställs i rätt ordning.
xf_pll_rest();
Relativt_Form_I18n::switch_to( 'en' );
Relativt_Form_I18n::switch_to( 'sv' );
$xf_inner = [ Relativt_Form_I18n::current(), pll__( 'Skicka' ) ];
Relativt_Form_I18n::restore();
$xf_outer = [ Relativt_Form_I18n::current(), pll__( 'Skicka' ), get_locale() ];
Relativt_Form_I18n::restore();
check( 'nästlade växlingar återställs i ordning', [ 'sv', 'Skicka' ] === $xf_inner && [ 'en', 'Send', 'en_GB' ] === $xf_outer && null === PLL()->curlang && 'sv_SE' === get_locale() && 'Skicka' === pll__( 'Skicka' ) );
Relativt_Form_I18n::restore();
check( 'ett extra restore() gör ingenting', 0 === Relativt_Form_I18n::depth() );

// Lämna processen som den var.
xf_pll_rest();
$GLOBALS['__pll']['translations'] = [];
xf_i18n_reset();

/* =============================================================================
 * Dynamiska alternativ och sidkontext (1.16.0)
 * ========================================================================== */
echo "\nDynamiska alternativ och sidkontext (1.16.0)\n";

require_once __DIR__ . '/regression-snapshots.php';

xf_pll_rest();
$GLOBALS['__pll']['translations'] = [];

/** Kursformuläret: ett tillfälle ur sajtens kod, ett fält som styrs av det, flerval och radio. */
function xf_dyn_form( array $over = [] ): array {
	return array_merge( xf_test_form(), [
		'xf_fields'       => [
			[ 'type' => 'text', 'key' => 'namn', 'label' => 'Namn', 'required' => 1 ],
			[ 'type' => 'email', 'key' => 'epost', 'label' => 'E-post', 'required' => 1 ],
			[ 'type' => 'select', 'key' => 'tillfalle', 'label' => 'Tillfälle', 'choices' => "standard : Ur textrutan", 'placeholder' => 'Välj tillfälle', 'required' => 1 ],
			[ 'type' => 'text', 'key' => 'resa', 'label' => 'Resväg', 'cond_field' => 'tillfalle', 'cond_value' => '20270202_plats' ],
			[ 'type' => 'radio', 'key' => 'plats', 'label' => 'Plats', 'choices' => "a : A\nb : B", 'default' => 'b' ],
			[ 'type' => 'checkboxes', 'key' => 'tillval', 'label' => 'Tillval', 'choices' => "lunch : Lunch\nmiddag : Middag" ],
			[ 'type' => 'buttons', 'key' => 'niva', 'label' => 'Nivå', 'choices' => "bas : Bas\npro : Pro" ],
		],
		'xf_rules'        => [ [ 'field' => 'tillfalle', 'value' => '20270301_webbaserad', 'email' => 'distans@exempel.se', 'subject' => '' ] ],
		'xf_post_context' => 1,
	], $over );
}

/** Kurstillfällen per post, som sajtens kod skulle läsa ur en ACF-repeater. */
$GLOBALS['__dyn_sessions'] = [
	82 => [
		[ 'value' => '20270202_plats', 'label' => '2–3 februari 2027 · På plats', 'disabled' => false ],
		[ 'value' => '20270301_webbaserad', 'label' => '1 mars 2027 · Distans (Fullbokat)', 'disabled' => true ],
		[ 'value' => '20270410_plats', 'label' => '10 april 2027 · På plats (Fåtal platser kvar)', 'disabled' => false ],
	],
	96 => [
		[ 'value' => '20270505_plats', 'label' => '5 maj 2027 · På plats', 'disabled' => false ],
	],
];
$GLOBALS['__dyn_calls'] = [];
$xf_dyn_filter = static function ( $list, $field, $form_id, $context ) {
	$GLOBALS['__dyn_calls'][] = [ 'key' => $field['key'], 'type' => $field['type'], 'form' => $form_id, 'context' => $context ];
	if ( 'tillfalle' === $field['key'] ) {
		return $GLOBALS['__dyn_sessions'][ $context['post_id'] ] ?? [];
	}
	if ( 'plats' === $field['key'] || 'tillval' === $field['key'] || 'niva' === $field['key'] ) {
		// Spärra det andra alternativet i de övriga fälttyperna.
		$list[1]['disabled'] = true;
	}
	return $list;
};

/** Ritar formuläret på post $post_id (0 = ingen enskild post). */
function xf_dyn_render( array $form, int $post_id, array $presets = [] ): string {
	$GLOBALS['__form']    = $form;
	$GLOBALS['__queried'] = $post_id;
	Relativt_Form::flush_fields_cache();
	$count = new ReflectionProperty( Relativt_Form::class, 'render_count' );
	xf_accessible( $count );
	$count->setValue( null, [] );
	return (string) call( Relativt_Form::instance(), 'render_form', [ 12, $presets, '' ] );
}

/** Kontextfältets värde ur markupen, eller null. */
function xf_dyn_token( string $html ): ?string {
	return preg_match( '/name="fields\[_xf_post\]" value="([^"]*)"/', $html, $m ) ? html_entity_decode( $m[1] ) : null;
}

/** Ett inskick till formulär 12; nollställer det ett inskick lämnar efter sig. */
function xf_dyn_submit( array $fields, array $extra = [] ) {
	$GLOBALS['__transients'] = [];
	$GLOBALS['__mail']       = [];
	$GLOBALS['__posts']      = [];
	$GLOBALS['__saved_meta'] = [];
	return Relativt_Form::instance()->rest_submit( new WP_REST_Request( xf_submit_body( [ 'fields' => $fields ] + $extra ) ) );
}

$GLOBALS['__public_posts'] = [ 82 => true, 96 => true ];
$GLOBALS['__titles']       = [ 82 => 'Kurs: Test 1 &amp; mer', 96 => 'Test 11' ];
$GLOBALS['__queried']      = 0;

// --- Utan inställningen och utan filter: som 1.15.0 ------------------------
$plain_html = xf_dyn_render( xf_dyn_form( [ 'xf_post_context' => 0 ] ), 82 );
check( 'av som standard: inget kontextfält i markupen', null === xf_dyn_token( $plain_html ) && ! str_contains( $plain_html, '_xf_post' ) );
check( 'utan filter: alternativen ur textrutan, inga spärrar', str_contains( $plain_html, 'Ur textrutan' ) && ! str_contains( $plain_html, 'disabled' ) && ! str_contains( $plain_html, 'is-disabled' ) );
$off_html = xf_dyn_render( xf_dyn_form(), 82 );
$uid_free = static fn( string $h ): string => (string) preg_replace( '/\bxf-12-\d+/', 'xf-12-UID', $h );
$stripped = (string) preg_replace( '/\t{4}<div class="xf-field xf-field--full xf-type-hidden xf-post-context"[^\n]*\n/', '', $off_html );
check( 'inställningen på utan filter: bara kontextfältet tillkommer', null !== xf_dyn_token( $off_html ) && $uid_free( $stripped ) === $uid_free( $plain_html ), substr( (string) json_encode( [ array_values( array_diff( explode( "\n", $uid_free( $stripped ) ), explode( "\n", $uid_free( $plain_html ) ) ) ) ] ), 0, 600 ) );

$seen_body = null;
add_filter( 'relativt_form_errors', function ( $errors, $form_id, $body ) use ( &$seen_body ) {
	$seen_body = $body;
	return $errors;
}, 10, 3 );
$GLOBALS['__form'] = xf_dyn_form( [ 'xf_post_context' => 0 ] );
Relativt_Form::flush_fields_cache();
$res = xf_dyn_submit( [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'tillfalle' => 'standard' ] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'av: inskicket går igenom som förut', 200 === $res->status );
check( 'av: $body får ingen post_id', is_array( $seen_body ) && ! array_key_exists( 'post_id', $seen_body ) );
check( 'av: metadatan får inga nya nycklar', ! array_key_exists( 'post_id', $last['_xf_meta'] ) && ! array_key_exists( 'post_title', $last['_xf_meta'] ) );
check( 'av: mailet saknar sidtitel och post-ID', ! str_contains( $GLOBALS['__mail'][0]['body'], 'Sidtitel' ) && ! str_contains( $GLOBALS['__mail'][0]['body'], 'Post-ID' ) );
$res = xf_dyn_submit( [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'tillfalle' => 'standard', '_xf_post' => '82:' . str_repeat( 'a', 64 ) ] );
check( 'av: ett påhittat kontextfält läses aldrig', 200 === $res->status && ! array_key_exists( 'post_id', $seen_body ) );
remove_all_filters( 'relativt_form_errors' );

// --- Sidkontexten ----------------------------------------------------------
$html  = xf_dyn_render( xf_dyn_form(), 82 );
$token = xf_dyn_token( $html );
check( 'på, enskild publik post: kontextfältet ritas med post-ID och signatur', null !== $token && 1 === preg_match( '/^82:[a-f0-9]{64}$/', $token ) );
check( 'kontextfältet är ett dolt fält som JS skickar med men inte validerar', str_contains( $html, 'class="xf-field xf-field--full xf-type-hidden xf-post-context" data-xf-key="_xf_post" hidden' ) );
check( 'signaturen är densamma vid varje rendering (tål sidcache)', $token === xf_dyn_token( xf_dyn_render( xf_dyn_form(), 82 ) ) );
check( 'en annan post ger en annan signatur', $token !== xf_dyn_token( xf_dyn_render( xf_dyn_form(), 96 ) ) );
check( 'arkiv eller ingen enskild post: inget kontextfält', null === xf_dyn_token( xf_dyn_render( xf_dyn_form(), 0 ) ) );
$GLOBALS['__public_posts'][ 50 ] = false;
check( 'en post som inte är publik (utkast, privat): inget kontextfält', null === xf_dyn_token( xf_dyn_render( xf_dyn_form(), 50 ) ) );

$post_of = static function ( $value ) use ( &$seen_body ): ?int {
	$seen_body = null;
	add_filter( 'relativt_form_errors', function ( $errors, $form_id, $body ) use ( &$seen_body ) {
		$seen_body = $body;
		return $errors;
	}, 10, 3 );
	$fields = [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'tillfalle' => 'standard' ];
	if ( null !== $value ) {
		$fields['_xf_post'] = $value;
	}
	$GLOBALS['__form'] = xf_dyn_form();
	Relativt_Form::flush_fields_cache();
	$res = xf_dyn_submit( $fields );
	remove_all_filters( 'relativt_form_errors' );
	return 200 === $res->status ? (int) $seen_body['post_id'] : -1;
};
check( 'giltig signatur: $body[post_id] är postens id', 82 === $post_of( $token ) );
check( 'utan kontextfält (markup från 1.15.0): post_id 0, inget fel', 0 === $post_of( null ) );
check( 'bytt post-ID med gammal signatur: 0, inget fel', 0 === $post_of( '96:' . substr( $token, 3 ) ) );
check( 'påhittad signatur: 0', 0 === $post_of( '82:' . str_repeat( 'f', 64 ) ) );
check( 'skräp i fältet: 0', 0 === $post_of( 'hej' ) && 0 === $post_of( '82' ) );
check( 'en lista i stället för en sträng: 0', 0 === $post_of( [ '82' ] ) );
$sign_other = call( $engine, 'sign', [ 'post|13|82' ] );
check( 'signatur för ett annat formulär gäller inte här', 0 === $post_of( '82:' . $sign_other ) );
$GLOBALS['__public_posts'][ 82 ] = false;
check( 'posten avpublicerad efter att sidan cachades: 0', 0 === $post_of( $token ) );
$GLOBALS['__public_posts'][ 82 ] = true;

// Metadatan, mailet, inskicket, CSV-exporten, vyn och integritetsexporten.
$GLOBALS['__form'] = xf_dyn_form();
Relativt_Form::flush_fields_cache();
$res  = xf_dyn_submit( [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'tillfalle' => 'standard', '_xf_post' => $token ] );
$last = end( $GLOBALS['__saved_meta'] );
$meta = $last['_xf_meta'];
check( 'metadatan får sidtitel och post-ID, titeln läst på servern', 'Kurs: Test 1 & mer' === ( $meta['post_title'] ?? null ) && 82 === ( $meta['post_id'] ?? null ) );
$body = $GLOBALS['__mail'][0]['body'];
check( 'mailet: Sidtitel och Post-ID direkt efter Skickat från', 1 === preg_match( '/Skickat från<\/th>.*?<\/tr><tr><th[^>]*>Sidtitel<\/th><td[^>]*>Kurs: Test 1 &amp; mer<\/td><\/tr><tr><th[^>]*>Post-ID<\/th><td[^>]*>82<\/td>/s', $body ) );
check( 'kontextfältet syns aldrig bland värdena', ! str_contains( serialize( $last['_xf_values'] ), '_xf_post' ) && ! str_contains( $body, '_xf_post' ) );
$GLOBALS['__postmeta'][ 4242 ] = $last;
ob_start();
$engine->render_entry_box( (object) [ 'ID' => 4242 ] );
$view = (string) ob_get_clean();
check( 'inskicket i wp-admin visar sidtitel och post-ID', str_contains( $view, '<th style="width:200px">Sidtitel</th><td>Kurs: Test 1 &amp; mer</td>' ) && str_contains( $view, '<th style="width:200px">Post-ID</th><td>82</td>' ) );
$data = call( $engine, 'privacy_data', [ 4242 ] );
check( 'integritetsexporten tar med sidtitel och post-ID', in_array( [ 'name' => 'Sidtitel', 'value' => 'Kurs: Test 1 & mer' ], $data, true ) && in_array( [ 'name' => 'Post-ID', 'value' => '82' ], $data, true ) );
unset( $GLOBALS['__postmeta'][ 4242 ] );

$csv = xf_regression_csv( [ 7001 => $last, 7002 => [ '_xf_form_id' => 12, '_xf_values' => [ [ 'key' => 'namn', 'label' => 'Sidtitel', 'value' => 'Ett fält som heter så', 'raw' => 'x', 'type' => 'text' ] ], '_xf_meta' => [ 'utm' => [ 'utm_source' => 'google' ] ] ] ] );
$csv_rows = array_map( static fn( $l ) => str_getcsv( $l, ';', '"', '\\' ), array_values( array_filter( explode( "\n", preg_replace( '/^\xEF\xBB\xBF/', '', $csv ) ) ) ) );
check( 'CSV: Sidtitel och Post-ID är de två sista kolumnerna', [ 'Sidtitel', 'Post-ID' ] === array_slice( $csv_rows[0] ?? [], -2 ) );
check( 'CSV: inskicket med sidkontext har titel och id sist', [ 'Kurs: Test 1 & mer', '82' ] === array_slice( $csv_rows[1] ?? [], -2 ) );
check( 'CSV: ett fält som heter "Sidtitel" krockar inte med kolumnen', in_array( 'Ett fält som heter så', $csv_rows[2] ?? [], true ) && [ '', '' ] === array_slice( $csv_rows[2] ?? [], -2 ) );
$csv_plain = xf_regression_csv( [ 7003 => [ '_xf_form_id' => 12, '_xf_values' => [], '_xf_meta' => [ 'utm' => [] ] ] ] );
check( 'CSV utan inskick med sidkontext: inga nya kolumner', ! str_contains( $csv_plain, 'Sidtitel' ) && ! str_contains( $csv_plain, 'Post-ID' ) );

// Inställningen på men ingen post (arkiv): post_id 0 i $body, inga nycklar i metadatan.
$res  = xf_dyn_submit( [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se', 'tillfalle' => 'standard' ] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'på men utan post: inga nya nycklar i metadatan och inga rader i mailet', 200 === $res->status && ! array_key_exists( 'post_id', $last['_xf_meta'] ) && ! str_contains( $GLOBALS['__mail'][0]['body'], 'Post-ID' ) );

// --- Filtret för alternativ --------------------------------------------------
add_filter( 'relativt_form_field_choices', $xf_dyn_filter, 10, 4 );

$GLOBALS['__dyn_calls'] = [];
$html = xf_dyn_render( xf_dyn_form(), 82 );
$calls = $GLOBALS['__dyn_calls'];
check( 'filtret körs för varje val-fält, och bara för dem', [ 'tillfalle', 'plats', 'tillval', 'niva' ] === array_column( $calls, 'key' ) );
check( 'filtret får listan, fältet, formulärets id och kontexten', 12 === $calls[0]['form'] && 'select' === $calls[0]['type'] && [ 'post_id' => 82, 'phase' => 'render' ] === $calls[0]['context'] );

check( 'rullistan visar postens tillfällen, inte textrutans', str_contains( $html, '2–3 februari 2027 · På plats' ) && ! str_contains( $html, 'Ur textrutan' ) );
check( 'spärrat alternativ i rullistan: disabled och klass', str_contains( $html, '<option value="20270301_webbaserad" class="is-disabled" disabled>1 mars 2027 · Distans (Fullbokat)</option>' ) );
check( 'öppet alternativ i rullistan: oförändrad markup', str_contains( $html, '<option value="20270202_plats">2–3 februari 2027 · På plats</option>' ) );
check( 'radio: det spärrade alternativet har disabled och klass på etiketten', 1 === preg_match( '/value="b" disabled><label class="xf-choice-label is-disabled"/', $html ) );
check( 'val-knappar: samma sak', 1 === preg_match( '/value="pro" disabled><label class="xf-choice-label is-disabled"/', $html ) );
check( 'flerval: disabled och klass på label.xf-check', 1 === preg_match( '/<label class="xf-check is-disabled" for="[^"]+"><input class="xf-check-input" type="checkbox" id="[^"]+" name="fields\[tillval\]\[\]" value="middag" disabled>/', $html ) );
check( 'spärrade alternativ syns, de tas inte bort', 3 === substr_count( $html, '<option value="2027' ) && str_contains( $html, 'Fullbokat' ) );
check( 'standardvärdet väljer aldrig ett spärrat alternativ', 1 === preg_match( '/value="b" disabled>/', $html ) && ! str_contains( $html, 'value="b" checked' ) );

$html = xf_dyn_render( xf_dyn_form(), 82, [ 'tillfalle' => '20270301_webbaserad', 'tillval' => 'lunch, middag', 'niva' => 'pro' ] );
check( 'shortcode-förval på ett spärrat tillfälle: inget väljs, platshållaren står kvar', ! str_contains( $html, 'value="20270301_webbaserad" selected' ) && str_contains( $html, '<option value="" selected="selected">Välj tillfälle</option>' ) );
check( 'shortcode-förval i flerval: det spärrade tas bort, det öppna står kvar', 1 === preg_match( '/value="lunch" checked="checked">/', $html ) && ! str_contains( $html, 'value="middag" checked' ) );
check( 'shortcode-förval på en spärrad val-knapp: inget väljs', ! str_contains( $html, 'value="pro" checked' ) );
$html = xf_dyn_render( xf_dyn_form(), 82, [ 'tillfalle' => '20270202_plats' ] );
check( 'förval på ett öppet tillfälle fungerar', str_contains( $html, '<option value="20270202_plats" selected="selected">' ) );
check( 'villkor på ett dynamiskt fält: Resväg syns när förvalet träffar', 1 === preg_match( '/data-xf-key="resa" data-xf-cond-field="tillfalle" data-xf-cond-value="20270202_plats">/', $html ) );

$html96 = xf_dyn_render( xf_dyn_form(), 96 );
check( 'samma formulär på en annan post ger den postens lista', str_contains( $html96, '5 maj 2027' ) && ! str_contains( $html96, 'februari' ) );
$GLOBALS['__dyn_calls'] = [];
$html0 = xf_dyn_render( xf_dyn_form( [ 'xf_post_context' => 0 ] ), 82 );
check( 'inställningen av: filtret får post_id 0 även på en kurssida', 0 === $GLOBALS['__dyn_calls'][0]['context']['post_id'] );
check( 'tom lista: fältet ritas utan alternativ och utan PHP-fel', str_contains( $html0, '<select class="xf-input xf-select"' ) && 1 === preg_match( '/<select[^>]*name="fields\[tillfalle\]"[^>]*><option value="" selected="selected">Välj tillfälle<\/option><\/select>/', $html0 ) );

// --- Validering mot den filtrerade listan ------------------------------------
$GLOBALS['__form'] = xf_dyn_form();
Relativt_Form::flush_fields_cache();
$token82 = xf_dyn_token( xf_dyn_render( xf_dyn_form(), 82 ) );
$token96 = xf_dyn_token( xf_dyn_render( xf_dyn_form(), 96 ) );
$person  = [ 'namn' => 'Anna', 'epost' => 'anna@exempel.se' ];

$GLOBALS['__dyn_calls'] = [];
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82 ] );
check( 'öppet tillfälle på rätt kurs: 200', 200 === $res->status );
check( 'valideringen kör filtret med fasen validate och postens id', [ 'post_id' => 82, 'phase' => 'validate' ] === $GLOBALS['__dyn_calls'][0]['context'] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'det sparade värdet är etiketten ur filtrets lista, tekniskt värde som raw', '2–3 februari 2027 · På plats' === value_of( $last['_xf_values'], 'tillfalle' ) && '20270202_plats' === ( array_values( array_filter( $last['_xf_values'], static fn( $v ) => 'tillfalle' === $v['key'] ) )[0]['raw'] ?? null ) );

$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270301_webbaserad', '_xf_post' => $token82 ] );
check( 'spärrat tillfälle (skickat förbi webbläsaren): 422 med choice_disabled vid fältet', 422 === $res->status && 'Alternativet går inte längre att välja.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
check( 'spärrat tillfälle: ingenting sparas eller mailas', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20260101_plats', '_xf_post' => $token82 ] );
check( 'passerat tillfälle (finns inte i listan): choice', 422 === $res->status && 'Ogiltigt val.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270505_plats', '_xf_post' => $token82 ] );
check( 'tillfälle från en annan kurs: choice', 422 === $res->status && 'Ogiltigt val.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270505_plats', '_xf_post' => '96:' . substr( (string) $token82, 3 ) ] );
check( 'bytt post-ID: behandlas som 0, och då finns inga tillfällen', 422 === $res->status && 'Ogiltigt val.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270505_plats', '_xf_post' => $token96 ] );
check( 'samma tillfälle på sin egen kurs: 200', 200 === $res->status );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '' ] );
check( 'obligatoriskt fält utan valbara alternativ (post 0, tom lista): required', 422 === $res->status && 'Fyll i detta fält.' === ( $res->data['errors']['tillfalle'] ?? '' ) );

// Fullbokat medan sidan var cachad: listan i markupen är gammal, valideringen ny.
$GLOBALS['__dyn_sessions'][82][0]['disabled'] = true;
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82 ] );
check( 'fullbokat efter att sidan cachades: avvisas med choice_disabled', 422 === $res->status && 'Alternativet går inte längre att välja.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
$GLOBALS['__dyn_sessions'][82][0]['disabled'] = false;

// Villkor som pekar på ett dynamiskt fält, på servern.
$res  = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', 'resa' => 'Tåg', '_xf_post' => $token82 ] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'villkor mot ett dynamiskt värde: Resväg följer med när det träffar', 200 === $res->status && 'Tåg' === value_of( $last['_xf_values'], 'resa' ) );
$res  = xf_dyn_submit( $person + [ 'tillfalle' => '20270410_plats', 'resa' => 'Tåg', '_xf_post' => $token82 ] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'och hoppas över när det inte träffar', 200 === $res->status && null === value_of( $last['_xf_values'], 'resa' ) );

// Mottagarregeln på det tekniska värdet fungerar mot den filtrerade listan.
$GLOBALS['__dyn_sessions'][82][1]['disabled'] = false;
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270301_webbaserad', '_xf_post' => $token82 ] );
check( 'mottagarregel på ett dynamiskt värde', 200 === $res->status && [ 'distans@exempel.se' ] === $GLOBALS['__mail'][0]['to'] );
$GLOBALS['__dyn_sessions'][82][1]['disabled'] = true;

// Övriga fälttyper.
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82, 'plats' => 'b' ] );
check( 'radio: spärrat värde ger choice_disabled', 422 === $res->status && isset( $res->data['errors']['plats'] ) && 'Alternativet går inte längre att välja.' === $res->data['errors']['plats'] );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82, 'niva' => 'pro' ] );
check( 'val-knappar: spärrat värde ger choice_disabled', 422 === $res->status && isset( $res->data['errors']['niva'] ) );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82, 'tillval' => [ 'lunch', 'middag' ] ] );
check( 'flerval: ett spärrat värde ger choice_disabled', 422 === $res->status && 'Alternativet går inte längre att välja.' === ( $res->data['errors']['tillval'] ?? '' ) );
$res  = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82, 'tillval' => [ 'lunch', 'okand' ] ] );
$last = end( $GLOBALS['__saved_meta'] );
check( 'flerval: okända värden rensas som förut', 200 === $res->status && 'Lunch' === value_of( $last['_xf_values'], 'tillval' ) );

// Meddelandet går att filtrera och översätta; det hålls utanför skriptets konfiguration.
add_filter( 'relativt_form_messages', static function ( $m ) {
	$m['choice_disabled'] = 'Fullbokat – välj ett annat tillfälle.';
	return $m;
} );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270301_webbaserad', '_xf_post' => $token82 ] );
check( 'choice_disabled går att byta med relativt_form_messages', 'Fullbokat – välj ett annat tillfälle.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
remove_all_filters( 'relativt_form_messages' );
$GLOBALS['__pll']['translations'] = [ 'en' => [ 'Alternativet går inte längre att välja.' => 'This option is no longer available.' ] ];
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270301_webbaserad', '_xf_post' => $token82 ], [ 'lang' => 'en' ] );
check( 'choice_disabled översätts i Polylang och kommer på sidans språk', 'This option is no longer available.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
$GLOBALS['__pll']['translations'] = [];
xf_pll_rest();
check( 'choice_disabled finns inte i messages() och därmed inte i skriptets konfiguration', ! isset( $engine->messages()['choice_disabled'] ) && ! str_contains( (string) json_encode( $engine->messages() ), 'längre att välja' ) );

// relativt_form_errors: post_id i $body, så att sajtens kod kan stoppa sena anmälningar.
add_filter( 'relativt_form_errors', static function ( $errors, $form_id, $body ) {
	if ( 82 === ( $body['post_id'] ?? 0 ) ) {
		$errors['tillfalle'] = 'Anmälan har stängt.';
	}
	return $errors;
}, 10, 3 );
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270202_plats', '_xf_post' => $token82 ] );
check( 'relativt_form_errors kan avvisa utifrån $body[post_id]', 422 === $res->status && 'Anmälan har stängt.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
remove_all_filters( 'relativt_form_errors' );

// --- Filtrets svar tolkas förlåtande ---------------------------------------------
$norm = static fn( $list ) => call( $engine, 'normalize_choices', [ $list ] );
check( 'lista med value/label/disabled', [ [ 'a' => 'A', 'b' => 'B' ], [ 'b' ] ] === $norm( [ [ 'value' => 'a', 'label' => 'A' ], [ 'value' => 'b', 'label' => 'B', 'disabled' => 1 ] ] ) );
check( 'värde => etikett fungerar också', [ [ 'x' => 'X', 'y' => 'Y' ], [] ] === $norm( [ 'x' => 'X', 'y' => 'Y' ] ) );
check( 'tomma värden hoppas över, dubbletter: första gäller, etikett saknas: värdet', [ [ 'a' => 'A', 'c' => 'c' ], [] ] === $norm( [ [ 'value' => '' ], [ 'value' => 'a', 'label' => 'A' ], [ 'value' => 'a', 'label' => 'Igen' ], [ 'value' => 'c' ] ] ) );
check( 'något annat än en lista ger en tom lista', [ [], [] ] === $norm( null ) && [ [], [] ] === $norm( 'skräp' ) );
check( 'numeriska värden fungerar (20270202)', [ [ 20270202 => '2 februari' ], [ '20270202' ] ] === $norm( [ [ 'value' => '20270202', 'label' => '2 februari', 'disabled' => true ] ] ) );
$GLOBALS['__dyn_sessions'][82][] = [ 'value' => '20270601', 'label' => 'Numeriskt', 'disabled' => true ];
$res = xf_dyn_submit( $person + [ 'tillfalle' => '20270601', '_xf_post' => $token82 ] );
check( 'ett spärrat numeriskt värde avvisas också', 422 === $res->status && 'Alternativet går inte längre att välja.' === ( $res->data['errors']['tillfalle'] ?? '' ) );
array_pop( $GLOBALS['__dyn_sessions'][82] );

// --- GET /form (headless): fasen definition, utan sidkontext -------------------
$GLOBALS['__dyn_calls'] = [];
$GLOBALS['__form']      = xf_dyn_form();
Relativt_Form::flush_fields_cache();
$def    = $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) );
$by_key = array_column( $def['fields'], null, 'key' );
check( '/form: filtret körs med fasen definition och post_id 0', [ 'post_id' => 0, 'phase' => 'definition' ] === $GLOBALS['__dyn_calls'][0]['context'] );
check( '/form: listan för post 0 (tom här)', [] === (array) $by_key['tillfalle']['choices'] && ! isset( $by_key['tillfalle']['disabled_choices'] ) );
check( '/form: spärrade alternativ i disabled_choices, bara på fält som har några', [ 'b' ] === ( $by_key['plats']['disabled_choices'] ?? null ) && ! isset( $by_key['namn']['disabled_choices'] ) && ! isset( $by_key['plats']['disabled'] ) );
check( '/form: inget kontextfält i definitionen', ! isset( $by_key['_xf_post'] ) );

// --- Flersteg: kontextfältet ligger utanför stegen och följer alltid med ---------
$ms = xf_ms_form( [ 'xf_post_context' => 1 ] );
$ms_html = xf_dyn_render( $ms, 82 );
$ctx_at = strpos( $ms_html, 'xf-post-context' );
check( 'flersteg: kontextfältet ritas efter stegen, inne i formuläret', false !== $ctx_at && strrpos( $ms_html, 'data-xf-step=' ) < $ctx_at && $ctx_at < strpos( $ms_html, '</form>' ) );

remove_all_filters( 'relativt_form_field_choices' );
$GLOBALS['__queried'] = 0;

// --- JSON-export och import --------------------------------------------------------
$GLOBALS['__form'] = xf_test_form();
$payload           = Relativt_Form_Portability::instance()->build_payload( 12 );
check( 'export: xf_post_context finns inte när det är av (exporten oförändrad)', ! array_key_exists( 'xf_post_context', $payload['settings'] ) );
$GLOBALS['__form'] = xf_dyn_form();
$payload           = Relativt_Form_Portability::instance()->build_payload( 12 );
check( 'export: xf_post_context följer med när det är på', true == ( $payload['settings']['xf_post_context'] ?? null ) );
check( 'import: xf_post_context finns i vitlistan som bool', 'bool' === ( ( new ReflectionClassConstant( Relativt_Form_Portability::class, 'TOP_FIELDS' ) )->getValue()['xf_post_context'] ?? null ) );

// --- Statistiken klarar värden som inte finns i textrutan ---------------------------
check( 'statistik: dynamiskt värde räknas på den sparade etiketten', [ '2–3 februari 2027 · På plats' ] === Relativt_Form_Stats::answer_labels( [ 'type' => 'select', 'choices' => [ 'standard' => 'Ur textrutan' ] ], [ 'value' => '2–3 februari 2027 · På plats', 'raw' => '20270202_plats' ] ) );

// --- Inställningen i byggaren -------------------------------------------------------
$field = xf_settings_field( 'field_xf_post_context' );
check( 'byggaren: "Koppla inskicket till sidan", av som standard', null !== $field && 'xf_post_context' === $field['name'] && 'true_false' === $field['type'] && 0 === $field['default_value'] );

check( 'how-to:n för dynamiska alternativ följer med i zip-filen', str_contains( (string) file_get_contents( __DIR__ . '/../build/build.php' ), "'docs/dynamiska-alternativ.md'" ) && is_file( __DIR__ . '/../docs/dynamiska-alternativ.md' ) );

$GLOBALS['__form']         = xf_test_form();
$GLOBALS['__public_posts'] = [];
$GLOBALS['__titles']       = [];
Relativt_Form::flush_fields_cache();


/* =============================================================================
 * Webhook per formulär (1.17.0)
 * ========================================================================== */
echo "\nWebhook (1.17.0)\n";

$wh = Relativt_Form_Webhook::instance();

/** Formulär med webhook på. Lagring på, IP av, om inget annat sägs. */
function xf_wh_form( array $over = [] ): array {
	return array_merge( xf_test_form(), [
		'xf_fields'                => array_merge( xf_test_form()['xf_fields'], [
			[ 'type' => 'checkboxes', 'key' => 'intressen', 'label' => 'Intressen', 'choices' => "a : A\nb : B\nc : C" ],
			[ 'type' => 'checkbox', 'key' => 'nyhetsbrev', 'label' => 'Nyhetsbrev' ],
		] ),
		'xf_log_ip'                => 0,
		'xf_webhook'               => 1,
		'xf_webhook_url'           => 'https://hooks.zapier.com/hooks/catch/1/abc/',
		'xf_webhook_header_name'   => 'X-Webhook-Secret',
		'xf_webhook_header_value'  => 'hemligt',
	], $over );
}

/** Nollställer allt ett inskick och en webhook lämnar efter sig. */
function xf_wh_reset( ?array $form = null ): void {
	$GLOBALS['__form']          = $form ?? xf_wh_form();
	$GLOBALS['__transients']    = [];
	$GLOBALS['__mail']          = [];
	$GLOBALS['__posts']         = [];
	$GLOBALS['__saved_meta']    = [];
	$GLOBALS['__safe_calls']    = [];
	$GLOBALS['__cron']          = [];
	$GLOBALS['__safe_remote']   = [ 'code' => 200, 'body' => '' ];
	$GLOBALS['__hooks']         = array_values( array_filter( $GLOBALS['__hooks'], static fn( $h ) => 'shutdown' !== $h['hook'] ) );
	Relativt_Form::flush_fields_cache();
}

/** Ett inskick; returnerar svaret och inskickets id (0 utan lagring). */
function xf_wh_submit( array $fields = [], array $extra = [] ): array {
	$res   = Relativt_Form::instance()->rest_submit( new WP_REST_Request( xf_submit_body( ( $fields ? [ 'fields' => $fields ] : [] ) + $extra ) ) );
	$entry = $GLOBALS['__saved_meta'] ? (int) array_key_last( $GLOBALS['__saved_meta'] ) : 0;
	return [ $res, $entry ];
}

/** Gör så att WP-Cron och get_post_meta ser det inskicket sparade. */
function xf_wh_persist( int $entry ): void {
	$GLOBALS['__postmeta'][ $entry ] = $GLOBALS['__saved_meta'][ $entry ] ?? [];
}

/** Kör en schemalagd webhookhändelse, som WP-Cron. */
function xf_wh_cron( int $entry ): void {
	xf_wh_persist( $entry );
	Relativt_Form_Webhook::instance()->run_scheduled( $entry );
	// Det run_scheduled skrev läses in igen, som från databasen.
	$GLOBALS['__postmeta'][ $entry ] = array_merge( $GLOBALS['__postmeta'][ $entry ], $GLOBALS['__saved_meta'][ $entry ] ?? [] );
}

$shutdowns = static fn(): int => count( array_filter( $GLOBALS['__hooks'], static fn( $h ) => 'shutdown' === $h['hook'] ) );
$person    = [ 'jagar' => 'foretag', 'namn' => 'Anna Andersson', 'epost' => 'anna@exempel.se', 'telefon' => '070-123 45 67', 'behov' => 'Interim', 'onskemal' => 'Ska inte med', 'intressen' => [ 'a', 'c' ], 'nyhetsbrev' => '1', 'audit' => 'Webb' ];

// --- Av som standard ----------------------------------------------------------
xf_wh_reset( xf_test_form() );
[ $res, $entry ] = xf_wh_submit( $person );
check( 'av: inskicket går igenom som förut', 200 === $res->status );
check( 'av: inget anrop, ingen shutdown-krok, ingen cron-händelse', [] === $GLOBALS['__safe_calls'] && 0 === $shutdowns() && [] === $GLOBALS['__cron'] );
check( 'av: inskicket får inga webhooknycklar', ! isset( $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ] ) && ! isset( $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_PAYLOAD ] ) );
xf_wh_reset( xf_wh_form( [ 'xf_webhook' => 0 ] ) );
xf_wh_submit( $person );
check( 'adress ifylld men reglaget av: inget skickas', [] === $GLOBALS['__safe_calls'] && [] === $GLOBALS['__cron'] && 0 === $shutdowns() );
xf_wh_reset( xf_wh_form( [ 'xf_webhook_url' => 'http://exempel.se/hook' ] ) );
xf_wh_submit( $person );
check( 'http i stället för https: räknas som av', [] === $GLOBALS['__safe_calls'] && [] === $GLOBALS['__cron'] && ! $wh->enabled( 12 ) );

// --- Mailet och svaret är desamma med och utan webhook ----------------------------
xf_wh_reset( xf_wh_form( [ 'xf_webhook' => 0 ] ) );
[ $res_off ] = xf_wh_submit( $person );
$mail_off    = $GLOBALS['__mail'];
xf_wh_reset();
[ $res_on, $entry ] = xf_wh_submit( $person );
$no_time = static fn( $m ) => preg_replace( '/\b\d{2}:\d{2}\b|\b\d{4}-\d{2}-\d{2}\b/', '', serialize( $m ) );
check( 'på: svaret till besökaren är detsamma', $res_off->status === $res_on->status && $res_off->data === $res_on->data );
check( 'på: mailet är detsamma och har redan gått', $no_time( $mail_off ) === $no_time( $GLOBALS['__mail'] ) && 1 === count( $GLOBALS['__mail'] ) );
check( 'på: inget anrop görs medan svaret byggs', [] === $GLOBALS['__safe_calls'] );

// Markupen är densamma: webhooken syns aldrig i formuläret.
$xf_uid = static fn( string $h ): string => (string) preg_replace( '/\bxf-12-\d+/', 'xf-12-UID', $h );
$xf_reset_count = static function (): void {
	$count = new ReflectionProperty( Relativt_Form::class, 'render_count' );
	xf_accessible( $count );
	$count->setValue( null, [] );
};
$GLOBALS['__form'] = xf_wh_form( [ 'xf_webhook' => 0, 'xf_webhook_url' => '', 'xf_webhook_header_name' => '', 'xf_webhook_header_value' => '' ] );
Relativt_Form::flush_fields_cache();
$xf_reset_count();
$xf_plain_html = $xf_uid( (string) call( $engine, 'render_form', [ 12, [], '' ] ) );
$GLOBALS['__form'] = xf_wh_form();
Relativt_Form::flush_fields_cache();
$xf_reset_count();
$xf_wh_html = $xf_uid( (string) call( $engine, 'render_form', [ 12, [], '' ] ) );
check( 'markupen är byte för byte densamma med webhooken på', $xf_plain_html === $xf_wh_html && ! str_contains( $xf_wh_html, 'zapier' ) && ! str_contains( $xf_wh_html, 'hemligt' ) );
xf_wh_reset();
[ $res_on, $entry ] = xf_wh_submit( $person );

// --- Utan finish-funktion och med lagring: WP-Cron gör försöket -------------------
check( 'testmiljön (CLI) har ingen finish-funktion', ! Relativt_Form_Webhook::can_finish_request() );
check( 'med lagring: försöket schemaläggs i WP-Cron, direkt', 1 === count( $GLOBALS['__cron'] ) && Relativt_Form_Webhook::CRON_HOOK === $GLOBALS['__cron'][0]['hook'] && [ $entry ] === $GLOBALS['__cron'][0]['args'] && abs( $GLOBALS['__cron'][0]['ts'] - time() ) <= 2 );
check( 'med lagring: ingen shutdown-krok', 0 === $shutdowns() );
$status = $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ] ?? [];
check( 'status Väntar, noll försök', 'pending' === ( $status['status'] ?? '' ) && 0 === ( $status['attempts'] ?? null ) );
$stored = $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_PAYLOAD ] ?? null;
check( 'datan sparas på inskicket som JSON-text', is_string( $stored ) && is_array( json_decode( $stored, true ) ) );

xf_wh_cron( $entry );
$call = $GLOBALS['__safe_calls'][0] ?? null;
check( 'WP-Cron skickar: ett anrop till adressen', 1 === count( $GLOBALS['__safe_calls'] ) && 'https://hooks.zapier.com/hooks/catch/1/abc/' === $call['url'] );
check( 'POST med Content-Type application/json och eget huvud', 'application/json; charset=utf-8' === ( $call['args']['headers']['Content-Type'] ?? '' ) && 'hemligt' === ( $call['args']['headers']['X-Webhook-Secret'] ?? '' ) );
check( 'timeout 10 sekunder, inga omdirigeringar', 10 === $call['args']['timeout'] && 0 === $call['args']['redirection'] );
check( 'kroppen är exakt den sparade JSON-texten', $stored === $call['args']['body'] );

$data = json_decode( (string) $call['args']['body'], true );
check( 'nycklarna enligt specifikationen', [ 'form_id', 'form_title', 'submission_id', 'submitted_at', 'fields', 'fields_display', 'meta' ] === array_keys( $data ) );
check( 'form_id, form_title och submission_id', 12 === $data['form_id'] && 'Kontaktformulär' === $data['form_title'] && $entry === $data['submission_id'] );
check( 'submitted_at är ISO 8601 med tidszon', 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/', $data['submitted_at'] ) );
check( 'fields: tekniska värden som besökaren skickade dem, fältnyckel som nyckel', 'foretag' === $data['fields']['jagar'] && 'Interim' === $data['fields']['behov'] && '070-123 45 67' === $data['fields']['telefon'] );
check( 'fields_display: telefonnumret normaliserat', '0701234567' === $data['fields_display']['telefon'] );
check( 'fields: flerval som lista, kryssruta som 1', [ 'a', 'c' ] === $data['fields']['intressen'] && '1' === $data['fields']['nyhetsbrev'] );
check( 'fields_display: visningsvärden (etikett, Ja)', 'Företag' === $data['fields_display']['jagar'] && 'A, C' === $data['fields_display']['intressen'] && 'Ja' === $data['fields_display']['nyhetsbrev'] );
check( 'dolda fält (ouppfyllt villkor) tas inte med, precis som i mejlet', ! array_key_exists( 'onskemal', $data['fields'] ) && ! array_key_exists( 'onskemal', $data['fields_display'] ) );
check( 'dolt fält av typen Dolt fält följer med', 'Webb' === $data['fields']['audit'] );
check( 'meta: sida, post_id 0 och tom titel utan sidkontext, utm som objekt', 'https://exempel.se/kontakt/' === $data['meta']['page'] && 0 === $data['meta']['post_id'] && '' === $data['meta']['post_title'] && [ 'utm_source' => 'google' ] === $data['meta']['utm'] );
check( 'meta: ip saknas när formuläret inte sparar den', ! array_key_exists( 'ip', $data['meta'] ) );
check( 'utm utan kampanjdata blir ett JSON-objekt, inte en lista', str_contains( Relativt_Form_Webhook::encode( $wh->payload( 12, [], [ 'utm' => [] ], 0 ) ), '"utm":{}' ) );

$status = $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'efter lyckat anrop: Skickad, ett försök, svarskod 200, tidpunkt', 'sent' === $status['status'] && 1 === $status['attempts'] && 200 === $status['code'] && '' !== $status['time'] );
$GLOBALS['__safe_calls'] = [];
xf_wh_cron( $entry );
check( 'en skickad webhook skickas inte igen av WP-Cron', [] === $GLOBALS['__safe_calls'] );

// IP följer med när den sparas.
xf_wh_reset( xf_wh_form( [ 'xf_log_ip' => 1 ] ) );
[ , $entry ] = xf_wh_submit( $person );
xf_wh_cron( $entry );
$data = json_decode( (string) ( $GLOBALS['__safe_calls'][0]['args']['body'] ?? '' ), true );
check( 'meta: ip när formuläret sparar den', '' !== (string) ( $_SERVER['REMOTE_ADDR'] ?? '' ) && $_SERVER['REMOTE_ADDR'] === ( $data['meta']['ip'] ?? null ), (string) json_encode( $data['meta'] ?? null ) );

// --- Misslyckanden och omförsök ---------------------------------------------------
xf_wh_reset();
[ , $entry ] = xf_wh_submit( $person );
$GLOBALS['__cron']        = [];
$GLOBALS['__safe_remote'] = [ 'code' => 500 ];
xf_wh_cron( $entry );
$status = $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'svarskod 500: Väntar, ett försök, svarskod sparad', 'pending' === $status['status'] && 1 === $status['attempts'] && 500 === $status['code'] && 'Svarskod 500.' === $status['error'] );
check( 'omförsöket schemaläggs om fem minuter', 1 === count( $GLOBALS['__cron'] ) && [ $entry ] === $GLOBALS['__cron'][0]['args'] && abs( $GLOBALS['__cron'][0]['ts'] - ( time() + 300 ) ) <= 2 );
$GLOBALS['__cron']        = [];
$GLOBALS['__safe_remote'] = new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' );
xf_wh_cron( $entry );
$status = $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'nätverksfel i omförsöket: Misslyckades, två försök, svarskod 0, felet sparat', 'failed' === $status['status'] && 2 === $status['attempts'] && 0 === $status['code'] && str_contains( $status['error'], 'timed out' ) );
check( 'inget tredje automatiskt försök', [] === $GLOBALS['__cron'] );
$GLOBALS['__safe_calls'] = [];
xf_wh_cron( $entry );
check( 'en misslyckad webhook skickas inte av WP-Cron på egen hand', [] === $GLOBALS['__safe_calls'] );

xf_wh_reset();
[ , $entry ] = xf_wh_submit( $person );
$GLOBALS['__safe_remote'] = [ 'code' => 302 ];
xf_wh_cron( $entry );
$GLOBALS['__safe_remote'] = [ 'code' => 204 ];
xf_wh_cron( $entry );
$status = $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'en omdirigering räknas som fel; omförsöket med 204 lyckas', 'sent' === $status['status'] && 2 === $status['attempts'] && 204 === $status['code'] );

// Webhooken avstängd medan ett försök väntar.
xf_wh_reset();
[ , $entry ] = xf_wh_submit( $person );
$GLOBALS['__form']['xf_webhook'] = 0;
xf_wh_cron( $entry );
$status = $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'avstängd innan försöket: inget skickas, status Misslyckades med förklaring', [] === $GLOBALS['__safe_calls'] && 'failed' === $status['status'] && str_contains( $status['error'], 'avstängd' ) );

// Inskicket raderat (gallring, integritetsverktyget) innan försöket.
$GLOBALS['__safe_calls'] = [];
$wh->run_scheduled( 987654 );
check( 'raderat inskick: WP-Cron gör ingenting', [] === $GLOBALS['__safe_calls'] );

// --- Med finish-funktion (LiteSpeed/PHP-FPM): efter svaret, i shutdown, även med lagring ---
$xf_fin = json_decode( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( __DIR__ . '/webhook-finish-request.php' ) ), true );
check( 'finish-funktion: inget anrop och ingen cron-händelse medan svaret byggs, en shutdown-krok', is_array( $xf_fin ) && true === $xf_fin['can_finish'] && [ 'calls' => 0, 'cron' => 0, 'shutdowns' => 1 ] === $xf_fin['before'] );
check( 'finish-funktion: ordningen är svar → svaret skickas klart → webhook', is_array( $xf_fin ) && [ 'response:200', 'finish', 'send' ] === $xf_fin['order'] );
check( 'finish-funktion: status Skickad på inskicket', is_array( $xf_fin ) && 'sent' === ( $xf_fin['status']['status'] ?? '' ) && 1 === $xf_fin['calls'] );

// --- Utan lagring: ett försök efter svaret, misslyckande till felloggen -------------
xf_wh_reset( xf_wh_form( [ 'xf_store' => 0 ] ) );
[ $res, $entry ] = xf_wh_submit( $person );
check( 'utan lagring: svaret är 200 och inget har skickats ännu', 200 === $res->status && 0 === $entry && [] === $GLOBALS['__safe_calls'] );
check( 'utan lagring: en shutdown-krok, ingen cron-händelse (inga personuppgifter i wp_options)', 1 === $shutdowns() && [] === $GLOBALS['__cron'] );
$xf_log = tempnam( sys_get_temp_dir(), 'xfwh' );
$xf_old_log = ini_set( 'error_log', $xf_log );
$GLOBALS['__safe_remote'] = [ 'code' => 503 ];
do_action( 'shutdown' );
ini_set( 'error_log', (string) $xf_old_log );
$logged = (string) file_get_contents( $xf_log );
unlink( $xf_log );
check( 'utan lagring: shutdown skickar en gång', 1 === count( $GLOBALS['__safe_calls'] ) );
$data = json_decode( (string) $GLOBALS['__safe_calls'][0]['args']['body'], true );
check( 'utan lagring: submission_id är null', array_key_exists( 'submission_id', $data ) && null === $data['submission_id'] );
check( 'utan lagring: misslyckandet loggas till PHP:s fellogg', str_contains( $logged, 'webhooken för formulär 12 misslyckades (Svarskod 503.)' ) );

// Varken lagring eller mail: besökaren får ett fel, och ingen webhook (ett nytt försök gav dubbletter).
xf_wh_reset( xf_wh_form( [ 'xf_store' => 0, 'xf_to' => 'inte-en-adress', 'xf_rules' => [] ] ) );
[ $res ] = xf_wh_submit( $person );
check( 'varken sparat eller mailat: 500 och ingen webhook', 500 === $res->status && 0 === $shutdowns() && [] === $GLOBALS['__cron'] );

// Mailet misslyckas men inskicket sparas: webhooken skickas ändå.
xf_wh_reset( xf_wh_form( [ 'xf_to' => 'inte-en-adress', 'xf_rules' => [] ] ) );
[ $res, $entry ] = xf_wh_submit( $person );
check( 'mailet misslyckades men inskicket sparades: webhooken skickas', 200 === $res->status && 1 === count( $GLOBALS['__cron'] ) );

// --- Filtren ------------------------------------------------------------------------
xf_wh_reset();
add_filter( 'relativt_form_values', static function ( $values ) {
	$values[] = [ 'key' => 'tillagd', 'label' => 'Tillagd', 'type' => 'text', 'raw' => 'X-1', 'value' => 'X 1' ];
	return $values;
} );
$seen_wh = null;
add_filter( 'relativt_form_webhook_payload', static function ( $data, $form_id, $values, $meta ) use ( &$seen_wh ) {
	$seen_wh          = [ $form_id, count( $values ), array_key_exists( 'page', $meta ), is_array( $data['fields'] ) && 'foretag' === $data['fields']['jagar'] && is_array( $data['meta']['utm'] ) ];
	$data['tillfalle_start'] = '2027-02-02';
	return $data;
}, 10, 4 );
add_filter( 'relativt_form_webhook_args', static function ( $args, $form_id, $data ) {
	$args['timeout']                 = 60;
	$args['headers']['X-Extra']      = 'ja';
	return $args;
}, 10, 3 );
[ , $entry ] = xf_wh_submit( $person );
xf_wh_cron( $entry );
$call = $GLOBALS['__safe_calls'][0];
$data = json_decode( (string) $call['args']['body'], true );
check( 'relativt_form_values: tillagda rader följer med', 'X-1' === ( $data['fields']['tillagd'] ?? null ) && 'X 1' === ( $data['fields_display']['tillagd'] ?? null ) );
check( 'relativt_form_webhook_payload: egna nycklar, får formulär-id, värden och meta', '2027-02-02' === ( $data['tillfalle_start'] ?? null ) && 12 === $seen_wh[0] && $seen_wh[1] > 5 && true === $seen_wh[2] );
check( 'relativt_form_webhook_payload: fields och meta.utm är vanliga arrayer i filtret', true === $seen_wh[3] );
check( 'relativt_form_webhook_args: egna huvuden, timeout kapas till 10', 'ja' === ( $call['args']['headers']['X-Extra'] ?? '' ) && 10 === $call['args']['timeout'] );
remove_all_filters( 'relativt_form_values' );
remove_all_filters( 'relativt_form_webhook_args' );
remove_all_filters( 'relativt_form_webhook_payload' );

xf_wh_reset();
add_filter( 'relativt_form_webhook_payload', static fn() => null );
[ , $entry ] = xf_wh_submit( $person );
check( 'payload-filtret returnerar null: inget skickas och inget sparas', [] === $GLOBALS['__cron'] && 0 === $shutdowns() && ! isset( $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_PAYLOAD ] ) );
remove_all_filters( 'relativt_form_webhook_payload' );

// --- Sidkontext (1.16.0) i webhooken --------------------------------------------------
xf_wh_reset( xf_wh_form( [ 'xf_post_context' => 1 ] ) );
$GLOBALS['__public_posts'] = [ 82 => true ];
$GLOBALS['__titles']       = [ 82 => 'Test 1' ];
$GLOBALS['__queried']      = 82;
$token = xf_dyn_token( (string) call( Relativt_Form::instance(), 'render_form', [ 12, [], '' ] ) );
$GLOBALS['__queried']      = 0;
[ , $entry ] = xf_wh_submit( $person + [ '_xf_post' => $token ] );
xf_wh_cron( $entry );
$data = json_decode( (string) ( $GLOBALS['__safe_calls'][0]['args']['body'] ?? '' ), true );
check( 'meta: post_id och post_title från sidkontexten', 82 === ( $data['meta']['post_id'] ?? null ) && 'Test 1' === ( $data['meta']['post_title'] ?? null ) );
check( 'kontextfältet följer inte med bland fälten', ! array_key_exists( '_xf_post', $data['fields'] ) );
$GLOBALS['__public_posts'] = [];
$GLOBALS['__titles']       = [];

// --- Flersteg: överhoppade steg tas inte med -------------------------------------------
xf_wh_reset( xf_ms_form( [ 'xf_webhook' => 1, 'xf_webhook_url' => 'https://exempel.se/hook' ] ) );
[ , $entry ] = xf_wh_submit( [ 'namn' => 'Bo', 'kundtyp' => 'privat', 'foretag' => 'Ska inte med', 'epost' => 'bo@exempel.se', 'epost2' => 'bo@exempel.se' ] );
xf_wh_cron( $entry );
$data = json_decode( (string) ( $GLOBALS['__safe_calls'][0]['args']['body'] ?? '' ), true );
check( 'flersteg: fält i ett överhoppat steg och bekräftelsefält tas inte med', is_array( $data ) && ! array_key_exists( 'foretag', $data['fields'] ) && ! array_key_exists( 'epost', $data['fields'] ) && ! array_key_exists( 'epost2', $data['fields'] ) );

// --- wp-admin: listan, inskicksvyn, skicka om ----------------------------------------------
xf_wh_reset();
[ , $entry ] = xf_wh_submit( $person );
$GLOBALS['__safe_remote'] = [ 'code' => 500 ];
xf_wh_cron( $entry );
xf_wh_cron( $entry );
xf_wh_persist( $entry );
$GLOBALS['__postmeta'][ $entry ] = array_merge( $GLOBALS['__postmeta'][ $entry ], $GLOBALS['__saved_meta'][ $entry ] );
ob_start();
$engine->entry_column( 'xf_mail', $entry );
$col = (string) ob_get_clean();
check( 'listan: Mail-kolumnen får en rad om webhooken', str_contains( $col, '<span style="color:#008a20">Skickat</span><br><span style="color:#b32d2e">Webhook: Misslyckades</span>' ) );
$GLOBALS['__postmeta'][ 5555 ] = [ '_xf_mail_ok' => '1' ];
ob_start();
$engine->entry_column( 'xf_mail', 5555 );
check( 'listan: inskick utan webhook ser ut som förut', '<span style="color:#008a20">Skickat</span>' === (string) ob_get_clean() );
ob_start();
$engine->render_entry_box( (object) [ 'ID' => $entry ] );
$box = (string) ob_get_clean();
check( 'inskicksvyn: status, svarskod, antal försök och Skicka om', str_contains( $box, '<h4>Webhook</h4>' ) && str_contains( $box, '<td>Misslyckades</td>' ) && str_contains( $box, '<td>500</td>' ) && str_contains( $box, '<td>2</td>' ) && str_contains( $box, 'action=relativt_form_webhook_resend&amp;entry=' . $entry ) && str_contains( $box, '>Skicka om</a>' ) );
ob_start();
$engine->render_entry_box( (object) [ 'ID' => 5555 ] );
check( 'inskicksvyn: inget webhookavsnitt för inskick utan webhook', ! str_contains( (string) ob_get_clean(), 'Webhook' ) );

// Skicka om för hand.
$GLOBALS['__can']          = true;
$GLOBALS['__safe_remote']  = [ 'code' => 200 ];
$GLOBALS['__safe_calls']   = [];
$_GET                      = [ 'entry' => (string) $entry, '_wpnonce' => 'giltig' ];
$redirect = '';
try {
	$wh->handle_resend();
} catch ( Xf_Redirect $e ) {
	$redirect = $e->getMessage();
}
$status = $GLOBALS['__saved_meta'][ $entry ][ Relativt_Form_Webhook::META_STATUS ];
check( 'skicka om: samma data skickas igen', 1 === count( $GLOBALS['__safe_calls'] ) && $GLOBALS['__postmeta'][ $entry ][ Relativt_Form_Webhook::META_PAYLOAD ] === $GLOBALS['__safe_calls'][0]['args']['body'] );
check( 'skicka om: status Skickad, tre försök, tillbaka till inskicket med besked', 'sent' === $status['status'] && 3 === $status['attempts'] && str_contains( $redirect, 'post=' . $entry ) && str_contains( $redirect, 'xf_webhook=ok-200' ) );
$_GET = [ 'entry' => (string) $entry, '_wpnonce' => 'fel' ];
$denied = false;
try {
	$wh->handle_resend();
} catch ( RuntimeException $e ) {
	$denied = true;
} catch ( Xf_Redirect $e ) {
}
check( 'skicka om: fel nonce nekas', $denied );
$GLOBALS['__can'] = false;
$_GET             = [ 'entry' => (string) $entry, '_wpnonce' => 'giltig' ];
$denied           = false;
try {
	$wh->handle_resend();
} catch ( RuntimeException $e ) {
	$denied = true;
} catch ( Xf_Redirect $e ) {
}
check( 'skicka om: utan behörighet nekas', $denied );

// --- Testinskick -------------------------------------------------------------------------
xf_wh_reset();
$GLOBALS['__can'] = true;
$_GET             = [ 'form' => '12', '_wpnonce' => 'giltig' ];
add_filter( 'relativt_form_webhook_payload', static function ( $data ) {
	$data['fran_filtret'] = true;
	return $data;
} );
$redirect = '';
try {
	$wh->handle_test();
} catch ( Xf_Redirect $e ) {
	$redirect = $e->getMessage();
}
remove_all_filters( 'relativt_form_webhook_payload' );
$data = json_decode( (string) ( $GLOBALS['__safe_calls'][0]['args']['body'] ?? '' ), true );
check( 'testinskick: skickas till den sparade adressen', 'https://hooks.zapier.com/hooks/catch/1/abc/' === ( $GLOBALS['__safe_calls'][0]['url'] ?? '' ) );
check( 'testinskick: formulärets riktiga fältnycklar, utan rubriker och bekräftelser', is_array( $data ) && [ 'jagar', 'namn', 'foretag', 'epost', 'telefon', 'behov', 'onskemal', 'meddelande', 'audit', 'intressen', 'nyhetsbrev' ] === array_keys( $data['fields'] ) );
check( 'testinskick: exempelvärden ur valen, test: true, genom payload-filtret', 'foretag' === $data['fields']['jagar'] && [ 'a' ] === $data['fields']['intressen'] && 'anna@exempel.se' === $data['fields']['epost'] && true === ( $data['test'] ?? null ) && true === ( $data['fran_filtret'] ?? null ) );
check( 'testinskick: tillbaka till formuläret med besked', str_contains( $redirect, 'post=12' ) && str_contains( $redirect, 'xf_webhook=ok-200' ) );
check( 'testinskick: inget inskick sparas, inget mail', [] === $GLOBALS['__posts'] && [] === $GLOBALS['__mail'] );

$_GET = [ 'xf_webhook' => 'code-404' ];
ob_start();
$wh->admin_notice();
check( 'besked om misslyckande visar svarskoden', str_contains( (string) ob_get_clean(), 'misslyckades (svarskod 404)' ) );
$_GET = [];
$GLOBALS['__can'] = false;

// --- Inställningarna och deras validering ---------------------------------------------------
$field = xf_settings_field( 'field_xf_webhook' );
check( 'byggaren: fliken Webhook med reglaget av som standard', null !== xf_settings_field( 'field_xf_tab_webhook' ) && null !== $field && 0 === $field['default_value'] && 'true_false' === $field['type'] );
check( 'byggaren: adress, huvudets namn och värde (lösenordsfält), testknapp', 'url' === ( xf_settings_field( 'field_xf_webhook_url' )['type'] ?? '' ) && 'text' === ( xf_settings_field( 'field_xf_webhook_header_name' )['type'] ?? '' ) && 'password' === ( xf_settings_field( 'field_xf_webhook_header_value' )['type'] ?? '' ) && 'message' === ( xf_settings_field( 'field_xf_webhook_test' )['type'] ?? '' ) );
check( 'adressen: http avvisas', is_string( $wh->validate_url( true, 'http://exempel.se/hook' ) ) );
check( 'adressen: användarnamn i adressen avvisas', is_string( $wh->validate_url( true, 'https://anna:hemligt@exempel.se/hook' ) ) );
check( 'adressen: https godkänns, tomt godkänns', true === $wh->validate_url( true, 'https://hooks.zapier.com/x' ) && true === $wh->validate_url( true, '' ) );
check( 'huvudet: X-Webhook-Secret godkänns', true === $wh->validate_header_name( true, 'X-Webhook-Secret' ) );
check( 'huvudet: Content-Type, Host och mellanslag avvisas', is_string( $wh->validate_header_name( true, 'Content-Type' ) ) && is_string( $wh->validate_header_name( true, 'host' ) ) && is_string( $wh->validate_header_name( true, 'X Secret' ) ) );
xf_wh_reset( xf_wh_form( [ 'xf_webhook_header_name' => 'Content-Type' ] ) );
[ , $entry ] = xf_wh_submit( $person );
xf_wh_cron( $entry );
check( 'ett reserverat huvud som ändå sparats skickas inte', 'application/json; charset=utf-8' === ( $GLOBALS['__safe_calls'][0]['args']['headers']['Content-Type'] ?? '' ) );

// --- JSON-export och import ----------------------------------------------------------------
$GLOBALS['__form'] = xf_wh_form();
$payload           = Relativt_Form_Portability::instance()->build_payload( 12 );
check( 'export: adressen och huvudets namn följer med', 'https://hooks.zapier.com/hooks/catch/1/abc/' === ( $payload['settings']['xf_webhook_url'] ?? null ) && 'X-Webhook-Secret' === ( $payload['settings']['xf_webhook_header_name'] ?? null ) );
check( 'export: av/på och hemligheten följer aldrig med', ! array_key_exists( 'xf_webhook', $payload['settings'] ) && ! array_key_exists( 'xf_webhook_header_value', $payload['settings'] ) && ! str_contains( (string) json_encode( $payload ), 'hemligt' ) );
$top = ( new ReflectionClassConstant( Relativt_Form_Portability::class, 'TOP_FIELDS' ) )->getValue();
check( 'import: av/på och hemligheten finns inte i vitlistan, så importen slår aldrig på webhooken', ! isset( $top['xf_webhook'] ) && ! isset( $top['xf_webhook_header_value'] ) && isset( $top['xf_webhook_url'] ) );
$GLOBALS['__form'] = xf_test_form();
$payload           = Relativt_Form_Portability::instance()->build_payload( 12 );
check( 'export utan webhook: inga nya nycklar', ! array_key_exists( 'xf_webhook_url', $payload['settings'] ) && ! array_key_exists( 'xf_webhook_header_name', $payload['settings'] ) );

// --- GET /form läcker ingenting -------------------------------------------------------------
$GLOBALS['__form'] = xf_wh_form();
Relativt_Form::flush_fields_cache();
check( '/form: varken adress eller hemlighet i definitionen', ! str_contains( (string) json_encode( $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) ) ), 'zapier' ) && ! str_contains( (string) json_encode( $engine->rest_form( new WP_REST_Request( [ 'id' => 12 ] ) ) ), 'hemligt' ) );

// --- Integritetstexten -------------------------------------------------------------------------
$GLOBALS['__privacy']   = [];
$GLOBALS['__get_posts'] = static fn( $args ) => 'xf_webhook' === ( $args['meta_key'] ?? '' ) ? [] : [];
$wh->privacy_policy();
check( 'integritetstext: ingen när inget formulär har webhook', [] === $GLOBALS['__privacy'] );
$GLOBALS['__get_posts'] = static fn( $args ) => 'xf_webhook' === ( $args['meta_key'] ?? '' ) && '1' === ( $args['meta_value'] ?? '' ) ? [ 12 ] : [];
$wh->privacy_policy();
check( 'integritetstext: registreras när ett formulär har webhook, med formulärets namn', str_contains( $GLOBALS['__privacy']['Relativt Formulär'] ?? '', 'Kontaktformulär' ) && str_contains( $GLOBALS['__privacy']['Relativt Formulär'], 'webhook' ) );
unset( $GLOBALS['__get_posts'] );

// --- Uppstart, avaktivering, zip ------------------------------------------------------------
$main = (string) file_get_contents( __DIR__ . '/../relativt-formular.php' );
check( 'klassen laddas och startas av huvudfilen', str_contains( $main, "includes/class-relativt-form-webhook.php'" ) && str_contains( $main, 'Relativt_Form_Webhook::instance();' ) );
check( 'avaktivering tar bort väntande webhookförsök ur WP-Cron', str_contains( $main, 'wp_clear_scheduled_hook( Relativt_Form_Webhook::CRON_HOOK );' ) && str_contains( (string) file_get_contents( __DIR__ . '/../uninstall.php' ), "wp_clear_scheduled_hook( 'relativt_form_webhook' );" ) );
check( 'WP-Cron-kroken är registrerad', [] !== array_filter( $GLOBALS['__hooks'], static fn( $h ) => Relativt_Form_Webhook::CRON_HOOK === $h['hook'] ) );
$xf_build = (string) file_get_contents( __DIR__ . '/../build/build.php' );
check( 'klassen och how-to:n följer med i zip-filen', str_contains( $xf_build, "'includes/class-relativt-form-webhook.php'" ) && str_contains( $xf_build, "'docs/webhook.md'" ) && is_file( __DIR__ . '/../docs/webhook.md' ) );

xf_wh_reset( xf_test_form() );
$GLOBALS['__postmeta'] = [];


/* =============================================================================
 * Cookie-samtycket i inskicket (1.18.0)
 *
 * Per formulär, av som standard. Riggen har haft RCC_VERSION och
 * rcc_get_settings() sedan 1.8.0-testerna, men inte rcc_get_consent(). Först
 * prövas därför läsningen av kakan för cookie-pluginets äldre versioner,
 * sedan med rcc_get_consent().
 * ========================================================================== */
echo "\nCookie-samtycket i inskicket (1.18.0)\n";

/** Skicka ett inskick och ge det sparade cookie-samtycket (null = inget sparat, false = inget inskick sparat). */
function xf_cc_submit( array $extra = [] ) {
	$GLOBALS['__transients'] = [];
	$GLOBALS['__mail']       = [];
	$GLOBALS['__posts']      = [];
	$GLOBALS['__saved_meta'] = [];
	$res = Relativt_Form::instance()->rest_submit( new WP_REST_Request( xf_submit_body( $extra ) ) );
	if ( 200 !== $res->status || ! $GLOBALS['__saved_meta'] ) {
		return false;
	}
	$saved = end( $GLOBALS['__saved_meta'] );
	return $saved[ Relativt_Form::COOKIE_CONSENT_META ] ?? null;
}

xf_wh_reset( xf_test_form() );
$GLOBALS['__rcc_settings'] = [ 'consent_version' => 2 ];
$xf_cc_cookie = static fn( array $c ): string => (string) json_encode( $c );
unset( $_COOKIE['relativt_cookie_consent'], $_SERVER['HTTP_ORIGIN'] );

// --- Inställningen: av som standard ---------------------------------------------
$engine->register_fields();
$xf_cc_field = xf_settings_field( 'field_xf_cookie_consent' );
check( 'byggaren: "Spara besökarens cookie-samtycke" under Lagring, av som standard, när cookie-pluginet finns', null !== $xf_cc_field && 'xf_cookie_consent' === $xf_cc_field['name'] && 'true_false' === $xf_cc_field['type'] && 0 === $xf_cc_field['default_value'] );
$xf_cc_keys = array_column( $GLOBALS['__field_groups']['group_xf_settings']['fields'], 'key' );
check( 'byggaren: direkt efter "Koppla inskicket till sidan"', array_search( 'field_xf_cookie_consent', $xf_cc_keys, true ) === array_search( 'field_xf_post_context', $xf_cc_keys, true ) + 1 );

$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => true, 'version' => 2 ] );
check( 'inställningen av (standard): inget sparas, trots cookie-plugin och kaka', null === xf_cc_submit() && false === $engine->cookie_consent_enabled( 12 ) );
$GLOBALS['__form']['xf_cookie_consent'] = 0;
check( 'inställningen uttryckligen av: inget sparas', null === xf_cc_submit() );
add_filter( 'relativt_form_store_cookie_consent', static fn() => true );
check( 'filtret kan inte slå på sparandet för ett formulär med inställningen av', null === xf_cc_submit() );
remove_all_filters( 'relativt_form_store_cookie_consent' );

$GLOBALS['__form']['xf_cookie_consent'] = 1;
Relativt_Form::flush_fields_cache();
check( 'inställningen på: cookie_consent_enabled() svarar ja', true === $engine->cookie_consent_enabled( 12 ) );
unset( $_COOKIE['relativt_cookie_consent'] );

// --- Läsningen av kakan (cookie-pluginet före 1.4.0) --------------------------
check( 'kakan saknas: inget val för båda', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'necessary' => true, 'statistics' => true, 'marketing' => false, 'version' => 2 ] );
check( 'statistik godkänd, marknadsföring nekad', [ 'statistics' => 'granted', 'marketing' => 'denied' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => true, 'version' => 2 ] );
check( 'båda godkända', [ 'statistics' => 'granted', 'marketing' => 'granted' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => false, 'marketing' => false, 'version' => 2 ] );
check( 'båda nekade (Endast nödvändiga)', [ 'statistics' => 'denied', 'marketing' => 'denied' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => false, 'marketing' => true, 'version' => '2' ] );
check( 'marknadsföring utan statistik, versionen som sträng', [ 'statistics' => 'denied', 'marketing' => 'granted' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => true, 'version' => 1 ] );
check( 'samtycke till en äldre samtyckesversion: inget val, som i cookie-pluginet', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$GLOBALS['__rcc_settings'] = [];
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => false ] );
check( 'kaka utan version (cookie-pluginet 1.0.0) och sajt utan version räknas som version 1', [ 'statistics' => 'granted', 'marketing' => 'denied' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => 'allow', 'marketing' => 'granted' ] );
check( 'allow och granted räknas som ja, som i formulärets skript', [ 'statistics' => 'granted', 'marketing' => 'granted' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => 'ja', 'version' => 1 ] );
check( 'okänt värde och saknad kategori räknas som nekat', [ 'statistics' => 'denied', 'marketing' => 'denied' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = '{trasig json';
check( 'trasig kaka: inget val, och inskicket går igenom', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = '"bara en sträng"';
check( 'kaka som inte är ett objekt: inget val', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = '{"statistics":true,"pad":"' . str_repeat( 'x', 5000 ) . '"}';
check( 'orimligt stor kaka läses inte', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$_COOKIE['relativt_cookie_consent'] = [ 'statistics' => 'true' ];
check( 'kaka som array (relativt_cookie_consent[x]=…) läses inte', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );

// --- Det som INTE får ändras: metadata, mail, åtgärden ------------------------
$GLOBALS['__rcc_settings'] = [ 'consent_version' => 2 ];
$xf_cc_seen = [];
add_action( 'relativt_form_submitted', static function ( $form_id, $values, $meta ) use ( &$xf_cc_seen ) { $xf_cc_seen[] = $meta; }, 10, 3 );
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => true, 'version' => 2 ] );
xf_cc_submit();
$xf_cc_a = [ end( $GLOBALS['__saved_meta'] )['_xf_meta'], $GLOBALS['__mail'][0]['body'] ];
unset( $_COOKIE['relativt_cookie_consent'] );
xf_cc_submit();
$xf_cc_b = [ end( $GLOBALS['__saved_meta'] )['_xf_meta'], $GLOBALS['__mail'][0]['body'] ];
$xf_cc_strip = static fn( array $m ) => array_diff_key( $m, [ 'date' => 1, 'time' => 1 ] );
check( 'metadatan (_xf_meta) är densamma oavsett samtycke, utan ny nyckel', $xf_cc_strip( $xf_cc_a[0] ) === $xf_cc_strip( $xf_cc_b[0] ) && ! array_key_exists( 'cookie_consent', $xf_cc_a[0] ) && ! str_contains( serialize( $xf_cc_a[0] ), 'granted' ) );
check( 'mailet nämner inte cookie-samtycket', ! str_contains( $xf_cc_a[1], 'Cookie-samtycke' ) && ! str_contains( $xf_cc_a[1], 'Godkänt' ) );
check( 'relativt_form_submitted får samma metadata som förut', 2 === count( $xf_cc_seen ) && $xf_cc_strip( $xf_cc_seen[0] ) === $xf_cc_strip( $xf_cc_seen[1] ) && ! str_contains( serialize( $xf_cc_seen ), 'granted' ) );
remove_all_filters( 'relativt_form_submitted' );

// --- Andra domäner (headless) och filtret ----------------------------------------
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => false, 'version' => 2 ] );
$_SERVER['HTTP_ORIGIN'] = 'https://exempel.se';
check( 'Origin från sajtens egen domän: sparas', [ 'statistics' => 'granted', 'marketing' => 'denied' ] === xf_cc_submit() );
$_SERVER['HTTP_ORIGIN'] = 'https://EXEMPEL.se';
check( 'domänen jämförs utan hänsyn till versaler', [ 'statistics' => 'granted', 'marketing' => 'denied' ] === xf_cc_submit() );
$_SERVER['HTTP_ORIGIN'] = 'https://frontend.exempel.app';
check( 'inskick från en annan domän (headless): inget sparas, inskicket går igenom', null === xf_cc_submit() );
$_SERVER['HTTP_ORIGIN'] = 'null';
check( 'Origin: null (sandlådad sida): inget sparas', null === xf_cc_submit() );
add_filter( 'relativt_form_store_cookie_consent', static fn( $store, $form_id ) => 12 === $form_id, 10, 2 );
$_SERVER['HTTP_ORIGIN'] = 'https://frontend.exempel.app';
check( 'filtret kan slå på sparandet för en annan domän, och får formulärets id', [ 'statistics' => 'granted', 'marketing' => 'denied' ] === xf_cc_submit() );
remove_all_filters( 'relativt_form_store_cookie_consent' );
add_filter( 'relativt_form_store_cookie_consent', static fn() => false );
unset( $_SERVER['HTTP_ORIGIN'] );
check( 'filtret false: inget sparas', null === xf_cc_submit() );
remove_all_filters( 'relativt_form_store_cookie_consent' );

$GLOBALS['__form']['xf_store'] = 0;
Relativt_Form::flush_fields_cache();
$GLOBALS['__mail']       = [];
$GLOBALS['__saved_meta'] = [];
$GLOBALS['__posts']      = [];
$xf_cc_res = $engine->rest_submit( new WP_REST_Request( xf_submit_body() ) );
check( 'lagring av: inget sparas, mailet går som förut', 200 === $xf_cc_res->status && [] === $GLOBALS['__saved_meta'] && 1 === count( $GLOBALS['__mail'] ) );
xf_wh_reset( array_merge( xf_test_form(), [ 'xf_cookie_consent' => 1 ] ) );

// --- JSON-export och import ---------------------------------------------------------
$GLOBALS['__form'] = xf_test_form();
check( 'export: xf_cookie_consent finns inte när det är av (exporten oförändrad)', ! array_key_exists( 'xf_cookie_consent', Relativt_Form_Portability::instance()->build_payload( 12 )['settings'] ) );
$GLOBALS['__form'] = array_merge( xf_test_form(), [ 'xf_cookie_consent' => 1 ] );
check( 'export: xf_cookie_consent följer med när det är på', true == ( Relativt_Form_Portability::instance()->build_payload( 12 )['settings']['xf_cookie_consent'] ?? null ) );
check( 'import: xf_cookie_consent finns i vitlistan som bool', 'bool' === ( ( new ReflectionClassConstant( Relativt_Form_Portability::class, 'TOP_FIELDS' ) )->getValue()['xf_cookie_consent'] ?? null ) );

// --- rcc_get_consent() (cookie-pluginet 1.4.0+) har företräde ---------------------
if ( ! function_exists( 'rcc_get_consent' ) ) {
	function rcc_get_consent() {
		if ( ( $GLOBALS['__rcc_consent'] ?? null ) instanceof Throwable ) {
			throw $GLOBALS['__rcc_consent'];
		}
		return $GLOBALS['__rcc_consent'] ?? null;
	}
}
$_COOKIE['relativt_cookie_consent'] = $xf_cc_cookie( [ 'statistics' => true, 'marketing' => true, 'version' => 2 ] );
$GLOBALS['__rcc_consent'] = null;
check( 'rcc_get_consent() svarar null: inget val, även om kakan säger något annat', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$GLOBALS['__rcc_consent'] = [ 'necessary' => true, 'statistics' => false, 'marketing' => true, 'id' => 'abcdefghijkl', 'version' => 2, 'timestamp' => '' ];
check( 'rcc_get_consent(): marknadsföring godkänd, statistik nekad', [ 'statistics' => 'denied', 'marketing' => 'granted' ] === xf_cc_submit() );
$GLOBALS['__rcc_consent'] = new RuntimeException( 'trasigt' );
check( 'ett undantag i cookie-pluginet stoppar inte inskicket: inget val', [ 'statistics' => 'none', 'marketing' => 'none' ] === xf_cc_submit() );
$GLOBALS['__rcc_consent'] = [ 'statistics' => true, 'marketing' => false ];

// --- Inskicksvyn, integritetsexporten, CSV ----------------------------------------
$xf_cc_entry = static function ( $consent, array $meta = [] ): array {
	$entry = [
		'_xf_form_id' => 12,
		'_xf_values'  => [ [ 'key' => 'namn', 'label' => 'Namn', 'value' => 'Anna', 'raw' => 'Anna', 'type' => 'text' ] ],
		'_xf_meta'    => $meta + [ 'date' => '2026-11-30', 'time' => '10:00', 'page' => 'https://exempel.se/kontakt/', 'utm' => [] ],
	];
	if ( null !== $consent ) {
		$entry[ Relativt_Form::COOKIE_CONSENT_META ] = $consent;
	}
	return $entry;
};
$xf_cc_view = static function ( array $entry ) use ( $engine ): string {
	$GLOBALS['__postmeta'][ 4343 ] = $entry;
	ob_start();
	$engine->render_entry_box( (object) [ 'ID' => 4343 ] );
	$html = (string) ob_get_clean();
	unset( $GLOBALS['__postmeta'][ 4343 ] );
	return $html;
};

$xf_cc_html = $xf_cc_view( $xf_cc_entry( [ 'statistics' => 'granted', 'marketing' => 'none' ] ) );
check( 'vyn: egen tabell Cookie-samtycke efter metadatan', 1 === preg_match( '/<h4>Metadata<\/h4>.*<\/table><h4>Cookie-samtycke<\/h4>/s', $xf_cc_html ) );
check( 'vyn: statistik och marknadsföring med läget i klartext', str_contains( $xf_cc_html, '<th style="width:200px">Statistik</th><td>Godkänt</td>' ) && str_contains( $xf_cc_html, '<th style="width:200px">Marknadsföring</th><td>Inget val</td>' ) );
$xf_cc_html = $xf_cc_view( $xf_cc_entry( [ 'statistics' => 'denied', 'marketing' => 'denied' ] ) );
check( 'vyn: Nekat', 2 === substr_count( $xf_cc_html, '<td>Nekat</td>' ) );
check( 'vyn: inskick utan cookie-samtycke (utan cookie-pluginet, före 1.18.0) visar ingenting om det', ! str_contains( $xf_cc_view( $xf_cc_entry( null ) ), 'Cookie-samtycke' ) );
check( 'vyn: ett okänt läge visas inte', ! str_contains( $xf_cc_view( $xf_cc_entry( [ 'statistics' => 'ja', 'marketing' => '<b>' ] ) ), 'Cookie-samtycke' ) );
check( 'vyn: ett skadat metafält visas inte', ! str_contains( $xf_cc_view( $xf_cc_entry( 'granted' ) ), 'Cookie-samtycke' ) );
check( 'vyn: den befintliga samtyckesrutan heter fortfarande Samtycke', str_contains( $xf_cc_view( $xf_cc_entry( [ 'statistics' => 'granted', 'marketing' => 'granted' ], [ 'consent' => 'Godkänt: Villkoren' ] ) ), '<th style="width:200px">Samtycke</th><td>Godkänt: Villkoren</td>' ) );

$GLOBALS['__postmeta'][ 4344 ] = $xf_cc_entry( [ 'statistics' => 'granted', 'marketing' => 'denied' ] );
$xf_cc_data = call( $engine, 'privacy_data', [ 4344 ] );
check( 'integritetsexporten tar med samtycket, sist', [ [ 'name' => 'Cookie-samtycke statistik', 'value' => 'Godkänt' ], [ 'name' => 'Cookie-samtycke marknadsföring', 'value' => 'Nekat' ] ] === array_slice( $xf_cc_data, -2 ) );
$GLOBALS['__postmeta'][ 4344 ] = $xf_cc_entry( null );
check( 'integritetsexporten utan samtycket: inga rader', ! str_contains( serialize( call( $engine, 'privacy_data', [ 4344 ] ) ), 'Cookie-samtycke' ) );
unset( $GLOBALS['__postmeta'][ 4344 ] );

// CSV-exporten körs i en egen process – utan Relativt Cookie Consent. Kolumnerna
// styrs av inskicken, inte av om cookie-pluginet är aktivt i exporten.
$xf_cc_rows = static fn( string $csv ) => array_map( static fn( $l ) => str_getcsv( $l, ';', '"', '\\' ), array_values( array_filter( explode( "\n", preg_replace( '/^\xEF\xBB\xBF/', '', $csv ) ) ) ) );
$xf_cc_csv  = $xf_cc_rows( xf_regression_csv( [
	8001 => $xf_cc_entry( [ 'statistics' => 'granted', 'marketing' => 'denied' ], [ 'post_title' => 'Kurs', 'post_id' => 82 ] ),
	8002 => $xf_cc_entry( null ),
	8003 => $xf_cc_entry( [ 'statistics' => 'none', 'marketing' => 'none' ] ),
] ) );
check( 'CSV: två kolumner allra sist, efter Sidtitel och Post-ID', [ 'Sidtitel', 'Post-ID', 'Cookie-samtycke statistik', 'Cookie-samtycke marknadsföring' ] === array_slice( $xf_cc_csv[0] ?? [], -4 ) );
check( 'CSV: läget i klartext', [ 'Kurs', '82', 'Godkänt', 'Nekat' ] === array_slice( $xf_cc_csv[1] ?? [], -4 ) );
check( 'CSV: inskick utan samtycket får tomma celler, skilt från Inget val', [ '', '' ] === array_slice( $xf_cc_csv[2] ?? [], -2 ) && [ 'Inget val', 'Inget val' ] === array_slice( $xf_cc_csv[3] ?? [], -2 ) );
check( 'CSV: lika många celler på varje rad som i rubriken', 1 === count( array_unique( array_map( 'count', $xf_cc_csv ) ) ) );
$xf_cc_plain = xf_regression_csv( [ 8004 => $xf_cc_entry( null ), 8005 => $xf_cc_entry( null, [ 'post_title' => 'Kurs', 'post_id' => 82 ] ) ] );
check( 'CSV utan inskick med samtycket: inga nya kolumner, Sidtitel och Post-ID fortfarande sist', ! str_contains( $xf_cc_plain, 'Cookie-samtycke' ) && [ 'Sidtitel', 'Post-ID' ] === array_slice( $xf_cc_rows( $xf_cc_plain )[0] ?? [], -2 ) );

// --- Rendering och skriptets konfiguration är orörda -----------------------------
check( 'inget om cookie-samtycket i markupen eller i skriptets konfiguration', ! str_contains( call( $engine, 'render_form', [ 12, [], '' ] ), 'cookie_consent' ) && ! str_contains( (string) json_encode( xf_read_config() ), 'cookieConsent' ) );

unset( $_COOKIE['relativt_cookie_consent'], $_SERVER['HTTP_ORIGIN'], $GLOBALS['__rcc_consent'] );
$GLOBALS['__rcc_settings'] = [];
$GLOBALS['__saved_meta']   = [];
xf_wh_reset( xf_test_form() );


/* =============================================================================
 * Regression mot 1.15.0 (1.16.0)
 *
 * Befintliga formulär får inte påverkas av en uppdatering: samma markup,
 * samma konfiguration till skriptet, samma REST-svar, samma mejl, samma
 * sparade inskick och samma CSV-rad. Facit genererades av
 * tests/regression-snapshots.php mot 1.15.0-koden. Båda körningarna sker i
 * egna processer, som på en sajt där bara pluginet är laddat – längre upp
 * har testerna definierat konstanter och laddat Polylang-mocken.
 * ========================================================================== */
echo "\nRegression mot 1.15.0\n";

$xf_reg_facit = json_decode( (string) file_get_contents( __DIR__ . '/fixtures/regression-1.15.0.json' ), true );
check( 'facit finns och täcker båda processerna', is_array( $xf_reg_facit ) && isset( $xf_reg_facit['utan-polylang'], $xf_reg_facit['polylang'] ) && count( $xf_reg_facit['utan-polylang'] ) >= 30 );

foreach ( [ 'utan-polylang' => '', 'polylang' => ' polylang' ] as $xf_reg_part => $xf_reg_arg ) {
	$xf_reg_raw = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( __DIR__ . '/regression-snapshots.php' ) . $xf_reg_arg );
	$xf_reg_now = json_decode( $xf_reg_raw, true );
	check( "regressionsskriptet går att köra ({$xf_reg_part})", is_array( $xf_reg_now ), 'utdata är inte JSON, börjar med: ' . substr( trim( $xf_reg_raw ), 0, 160 ) );
	$xf_reg_now = is_array( $xf_reg_now ) ? $xf_reg_now : [];

	check( "samma uppsättning fall som i facit ({$xf_reg_part})", array_keys( $xf_reg_now ) === array_keys( (array) $xf_reg_facit[ $xf_reg_part ] ) );
	foreach ( (array) $xf_reg_facit[ $xf_reg_part ] as $xf_reg_name => $xf_reg_expected ) {
		$xf_reg_actual = $xf_reg_now[ $xf_reg_name ] ?? null;
		// Varje del för sig, så att en avvikelse pekar ut vad som ändrats.
		if ( is_array( $xf_reg_expected ) && isset( $xf_reg_expected['svar'] ) ) {
			foreach ( [ 'svar', 'mejl', 'inskick', 'csv', 'vy', 'integritet' ] as $xf_reg_part_key ) {
				check( "{$xf_reg_name} – {$xf_reg_part_key}: identisk med 1.15.0", ( $xf_reg_actual[ $xf_reg_part_key ] ?? null ) === $xf_reg_expected[ $xf_reg_part_key ] );
			}
			continue;
		}
		check( "{$xf_reg_name}: identisk med 1.15.0", $xf_reg_actual === $xf_reg_expected );
	}
}

/*
 * 1.18.0: samma fall på en sajt MED Relativt Cookie Consent och en besökare
 * som godkänt statistik men nekat marknadsföring. Skriptets konfiguration
 * jämförs inte: med cookie-pluginet har den sedan 1.7.0 rccCookie och
 * rccConsentVersion.
 *
 *   rcc    – formulärens inställning av (standard). Allt ska vara identiskt
 *            med 1.15.0, utan undantag.
 *   rcc-pa – inställningen på i alla formulär. Det enda som får skilja sig är
 *            det 1.18.0 lägger till – metafältet, två CSV-kolumner sist, en
 *            tabell sist i vyn, två rader sist i integritetsexporten och
 *            inställningen i JSON-exporten. Det plockas bort, och sedan ska
 *            allt vara identiskt.
 */
echo "\nRegression mot 1.15.0 med Relativt Cookie Consent, inställningen av (1.18.0)\n";

$xf_rcc_raw = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( __DIR__ . '/regression-snapshots.php' ) . ' rcc' );
$xf_rcc_now = json_decode( $xf_rcc_raw, true );
check( 'regressionsskriptet går att köra (rcc)', is_array( $xf_rcc_now ), 'utdata är inte JSON, börjar med: ' . substr( trim( $xf_rcc_raw ), 0, 160 ) );
$xf_rcc_now = is_array( $xf_rcc_now ) ? $xf_rcc_now : [];
check( 'samma uppsättning fall som i facit (rcc)', array_keys( $xf_rcc_now ) === array_keys( (array) $xf_reg_facit['utan-polylang'] ) );
foreach ( (array) $xf_reg_facit['utan-polylang'] as $xf_reg_name => $xf_reg_expected ) {
	if ( 'config' === $xf_reg_name ) {
		continue;
	}
	$xf_reg_actual = $xf_rcc_now[ $xf_reg_name ] ?? null;
	if ( is_array( $xf_reg_expected ) && isset( $xf_reg_expected['svar'] ) ) {
		foreach ( [ 'svar', 'mejl', 'inskick', 'csv', 'vy', 'integritet' ] as $xf_reg_part_key ) {
			check( "{$xf_reg_name} – {$xf_reg_part_key}: identisk med 1.15.0 (rcc)", ( $xf_reg_actual[ $xf_reg_part_key ] ?? null ) === $xf_reg_expected[ $xf_reg_part_key ] );
		}
		continue;
	}
	check( "{$xf_reg_name}: identisk med 1.15.0 (rcc)", $xf_reg_actual === $xf_reg_expected );
}

echo "\nRegression mot 1.15.0 med Relativt Cookie Consent, inställningen på (1.18.0)\n";

$xf_rcc_raw = (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' . escapeshellarg( __DIR__ . '/regression-snapshots.php' ) . ' rcc-pa' );
$xf_rcc_now = json_decode( $xf_rcc_raw, true );
check( 'regressionsskriptet går att köra (rcc-pa)', is_array( $xf_rcc_now ), 'utdata är inte JSON, börjar med: ' . substr( trim( $xf_rcc_raw ), 0, 160 ) );
$xf_rcc_now = is_array( $xf_rcc_now ) ? $xf_rcc_now : [];
check( 'samma uppsättning fall som i facit (rcc-pa)', array_keys( $xf_rcc_now ) === array_keys( (array) $xf_reg_facit['utan-polylang'] ) );
check( 'JSON-exporten har inställningen på', true == ( $xf_rcc_now['kontakt/json-export']['settings']['xf_cookie_consent'] ?? null ) );
unset( $xf_rcc_now['kontakt/json-export']['settings']['xf_cookie_consent'] );

$xf_rcc_view_add = '<h4>Cookie-samtycke</h4><table class="widefat striped"><tbody><tr><th style="width:200px">Statistik</th><td>Godkänt</td></tr><tr><th style="width:200px">Marknadsföring</th><td>Nekat</td></tr></tbody></table><p class="description">Besökarens val i cookie-rutan när formuläret skickades.</p>';
$xf_rcc_csv_head = ';"Cookie-samtycke statistik";"Cookie-samtycke marknadsföring"';
$xf_rcc_csv_row  = ";Godkänt;Nekat\n";
$xf_rcc_priv     = [ [ 'name' => 'Cookie-samtycke statistik', 'value' => 'Godkänt' ], [ 'name' => 'Cookie-samtycke marknadsföring', 'value' => 'Nekat' ] ];
$xf_rcc_stored   = 0;

foreach ( (array) $xf_reg_facit['utan-polylang'] as $xf_reg_name => $xf_reg_expected ) {
	if ( 'config' === $xf_reg_name ) {
		continue;
	}
	$xf_reg_actual = $xf_rcc_now[ $xf_reg_name ] ?? null;
	if ( ! ( is_array( $xf_reg_expected ) && isset( $xf_reg_expected['svar'] ) ) ) {
		check( "{$xf_reg_name}: identisk med 1.15.0 (rcc-pa)", $xf_reg_actual === $xf_reg_expected );
		continue;
	}

	$xf_reg_actual = is_array( $xf_reg_actual ) ? $xf_reg_actual : [];
	$xf_rcc_has    = null !== ( $xf_reg_expected['vy'] ?? null ); // Ett sparat inskick.
	$xf_rcc_ok     = true;

	if ( $xf_rcc_has ) {
		$xf_rcc_stored++;
		$xf_rcc_ok = $xf_rcc_ok && [ 'statistics' => 'granted', 'marketing' => 'denied' ] === ( $xf_reg_actual['inskick']['meta'][ Relativt_Form::COOKIE_CONSENT_META ] ?? null );
		unset( $xf_reg_actual['inskick']['meta'][ Relativt_Form::COOKIE_CONSENT_META ] );

		$xf_rcc_csv  = (string) ( $xf_reg_actual['csv'] ?? '' );
		$xf_rcc_nl   = strpos( $xf_rcc_csv, "\n" );
		$xf_rcc_ok   = $xf_rcc_ok && false !== $xf_rcc_nl && str_ends_with( substr( $xf_rcc_csv, 0, (int) $xf_rcc_nl ), $xf_rcc_csv_head ) && str_ends_with( $xf_rcc_csv, $xf_rcc_csv_row );
		if ( $xf_rcc_ok ) {
			$xf_rcc_csv = substr( $xf_rcc_csv, 0, (int) $xf_rcc_nl - strlen( $xf_rcc_csv_head ) ) . substr( $xf_rcc_csv, (int) $xf_rcc_nl, - strlen( $xf_rcc_csv_row ) ) . "\n";
		}
		$xf_reg_actual['csv'] = $xf_rcc_csv;

		$xf_rcc_ok = $xf_rcc_ok && str_contains( (string) $xf_reg_actual['vy'], $xf_rcc_view_add );
		$xf_reg_actual['vy'] = str_replace( $xf_rcc_view_add, '', (string) $xf_reg_actual['vy'] );

		$xf_rcc_ok = $xf_rcc_ok && $xf_rcc_priv === array_slice( (array) $xf_reg_actual['integritet'], -2 );
		$xf_reg_actual['integritet'] = array_slice( (array) $xf_reg_actual['integritet'], 0, -2 );
	}
	check( "{$xf_reg_name} – tillägget från 1.18.0 finns, och bara där det ska", $xf_rcc_ok );
	foreach ( [ 'svar', 'mejl', 'inskick', 'csv', 'vy', 'integritet' ] as $xf_reg_part_key ) {
		check( "{$xf_reg_name} – {$xf_reg_part_key}: identisk med 1.15.0 (rcc-pa)", ( $xf_reg_actual[ $xf_reg_part_key ] ?? null ) === $xf_reg_expected[ $xf_reg_part_key ] );
	}
}
check( 'fallen täcker sparade inskick', $xf_rcc_stored >= 10 );

echo "\n" . str_repeat( '─', 50 ) . "\n";
printf( "%d godkända, %d underkända\n\n", $passed, $failed );
exit( $failed > 0 ? 1 : 0 );
