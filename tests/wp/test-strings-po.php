<?php
use DeVorba\Admin\PoTransfer;
use DeVorba\Cli\StringsCommand;
use DeVorba\Strings\Po;
use DeVorba\Strings\Store;

require_once __DIR__ . '/test-admin.php';

function devorba_po_string( string $text, string $domain = 'pd', string $context = '' ): int {
	return Store::register( $domain, md5( $text ), $text, $context );
}

function devorba_po_file( string $content, string $name = 'x.po' ): array {
	$tmp = tempnam( sys_get_temp_dir(), 'dvpo' );
	file_put_contents( $tmp, $content );
	return array(
		'name'     => $name,
		'tmp_name' => $tmp,
		'error'    => UPLOAD_ERR_OK,
		'size'     => strlen( $content ),
	);
}

function test_po_roundtrip() {
	devorba_test_langs();
	$a = devorba_po_string( 'Hello "world"' );
	$b = devorba_po_string( 'Line one' . "\n" . 'Line two' );
	$c = devorba_po_string( 'Post', 'pd', 'verb' );
	$d = Store::register( 'pd', '[opt]blogname', 'My Blog' );
	devorba_po_string( 'Untranslated' );
	devorba_po_string( 'Other domain text', 'other' );
	Store::set_translation( $a, 'en', 'Salut "lume"' );
	Store::set_translation( $b, 'en', 'Prima' . "\n" . 'A doua' );
	Store::set_translation( $c, 'en', 'Posteaza' );
	Store::set_translation( $d, 'en', 'Blogul meu' );

	$po = Po::export( 'pd', 'en' );
	devorba_assert( false !== strpos( $po, 'msgctxt "verb"' ), 'context exported as msgctxt' );
	devorba_assert( false !== strpos( $po, 'msgid "Hello \"world\""' ), 'msgid is the original text' );
	devorba_assert( false !== strpos( $po, '"Language: en_US\n"' ), 'Language header from the locale' );
	devorba_assert( false !== strpos( $po, '"Plural-Forms: nplurals=2; plural=(n != 1);\n"' ), 'Plural-Forms header' );
	devorba_assert( false !== strpos( $po, '"X-Generator: DeVorbaWP\n"' ), 'X-Generator header' );
	devorba_assert( false === strpos( $po, 'Other domain text' ), 'other domains are not exported' );
	devorba_assert( false !== strpos( Po::export( 'pd', 'ru' ), 'nplurals=3;' ), 'Plural-Forms differs by language' );
	devorba_assert( null !== Po::parse( $po ), 'the export parses back as PO' );

	foreach ( array( $a, $b, $c, $d ) as $id ) {
		Store::set_translation( $id, 'en', '' );
	}
	devorba_assert_eq( Store::map( 'en' ), array(), 'translations cleared' );
	$r = Po::import( $po, 'pd', 'en' );
	devorba_assert_eq( $r['updated'], 4, 'four translations imported' );
	devorba_assert_eq( $r['unknown'], array(), 'nothing unknown' );
	devorba_assert_eq( $r['skipped'], 1, 'the untranslated entry is skipped' );
	$en = Store::map( 'en' );
	devorba_assert_eq( $en['pd'][''][ md5( 'Hello "world"' ) ] ?? null, 'Salut "lume"', 'quotes survive' );
	devorba_assert_eq( $en['pd'][''][ md5( "Line one\nLine two" ) ] ?? null, "Prima\nA doua", 'line breaks survive' );
	devorba_assert_eq( $en['pd']['verb'][ md5( 'Post' ) ] ?? null, 'Posteaza', 'context survives' );
	devorba_assert_eq( $en['pd']['']['[opt]blogname'] ?? null, 'Blogul meu', 'registered string matched by its value' );
	devorba_assert_eq( Po::filename( 'my theme/../x', 'pt-br' ), 'my-theme-..-x-pt_BR.po', 'file name is sanitised' );
}

function test_po_import_unknown_strings() {
	devorba_test_langs();
	devorba_po_string( 'Known' );
	$po = "msgid \"\"\nmsgstr \"\"\n\"Content-Type: text/plain; charset=UTF-8\\n\"\n\n"
		. "msgid \"Known\"\nmsgstr \"Cunoscut\"\n\n"
		. "msgid \"Brand new\"\nmsgstr \"Nou\"\n\n"
		. "msgctxt \"menu\"\nmsgid \"Brand new\"\nmsgstr \"Nou meniu\"\n";
	$r = Po::import( $po, 'pd', 'en' );
	devorba_assert_eq( array( $r['updated'], $r['registered'], $r['skipped'] ), array( 1, 0, 0 ), 'only the known string is updated' );
	devorba_assert_eq( $r['unknown'], array( 'Brand new', 'Brand new' ), 'unknown msgids are reported' );
	devorba_assert_eq( Store::find( 'pd', md5( 'Brand new' ) ), null, 'unknown strings are not registered by default' );

	$r = Po::import( $po, 'pd', 'en', true );
	devorba_assert_eq( array( $r['updated'], $r['registered'], $r['unknown'] ), array( 3, 2, array() ), 'unknown strings registered and translated' );
	$en = Store::map( 'en' );
	devorba_assert_eq( $en['pd'][''][ md5( 'Brand new' ) ] ?? null, 'Nou', 'registered string translated' );
	devorba_assert_eq( $en['pd']['menu'][ md5( 'Brand new' ) ] ?? null, 'Nou meniu', 'registered with its context' );
	devorba_assert( null !== Store::find( 'pd', md5( 'Brand new' ), 'menu' ), 'row exists' );

	$bad = Po::import( 'this is not a po file at all', 'pd', 'en' );
	devorba_assert( ! empty( $bad['error'] ), 'garbage is rejected' );
	devorba_assert( ! empty( Po::import( $po, 'pd', '../x' )['error'] ), 'invalid language is rejected' );
}

function test_po_import_skips_fuzzy_and_empty() {
	devorba_test_langs();
	devorba_po_string( 'Fuzzy one' );
	devorba_po_string( 'Empty one' );
	devorba_po_string( 'Good one' );
	$po = "msgid \"\"\nmsgstr \"\"\n\"Language: en_US\\n\"\n\n"
		. "#, fuzzy\nmsgid \"Fuzzy one\"\nmsgstr \"Dubios\"\n\n"
		. "msgid \"Empty one\"\nmsgstr \"\"\n\n"
		. "msgid \"Good one\"\nmsgstr \"Bun\"\n";
	$r = Po::import( $po, 'pd', 'en', true );
	devorba_assert_eq( array( $r['updated'], $r['skipped'], $r['registered'], $r['unknown'] ), array( 1, 2, 0, array() ), 'fuzzy and empty entries are skipped' );
	$en = Store::map( 'en' );
	devorba_assert_eq( isset( $en['pd'][''][ md5( 'Fuzzy one' ) ] ), false, 'fuzzy not stored' );
	devorba_assert_eq( isset( $en['pd'][''][ md5( 'Empty one' ) ] ), false, 'empty not stored' );
	devorba_assert_eq( $en['pd'][''][ md5( 'Good one' ) ] ?? null, 'Bun', 'good entry stored' );

	// Untrusted upload: markup the original lacks is refused (P7), and counted.
	$r = Po::import( "msgid \"Good one\"\nmsgstr \"Bun <script>alert(1)</script><b>ok</b>\"\n", 'pd', 'en', false, true );
	devorba_assert_eq( Store::map( 'en' )['pd'][''][ md5( 'Good one' ) ] ?? null, 'Bun', 'unsafe translation not imported' );
	devorba_assert_eq( array( $r['unsafe'], $r['skipped'], $r['updated'] ), array( 1, 1, 0 ), 'counted as unsafe and skipped' );
}

function test_po_plural_and_context() {
	devorba_test_langs();
	devorba_po_string( '%d item', 'pd', 'cart' );
	devorba_po_string( '%d items', 'pd', 'cart' );
	devorba_po_string( '%d item' );
	// A registered string and a gettext-style one with the same text: both are updated.
	$named = Store::register( 'pd', '[opt]label', 'Shared text' );
	$gt    = devorba_po_string( 'Shared text' );
	$po    = "msgid \"\"\nmsgstr \"\"\n\"Language: en_US\\n\"\n\n"
		. "msgctxt \"cart\"\nmsgid \"%d item\"\nmsgid_plural \"%d items\"\nmsgstr[0] \"%d articol\"\nmsgstr[1] \"%d articole\"\nmsgstr[2] \"ignored\"\n\n"
		. "msgid \"Shared text\"\nmsgstr \"Text comun\"\n";
	$r  = Po::import( $po, 'pd', 'en' );
	devorba_assert_eq( array( $r['updated'], $r['skipped'], $r['unknown'] ), array( 4, 0, array() ), 'two plural forms and two shared rows updated' );
	$en = Store::map( 'en' );
	devorba_assert_eq( $en['pd']['cart'][ md5( '%d item' ) ] ?? null, '%d articol', 'singular form' );
	devorba_assert_eq( $en['pd']['cart'][ md5( '%d items' ) ] ?? null, '%d articole', 'plural form' );
	devorba_assert_eq( isset( $en['pd'][''][ md5( '%d item' ) ] ), false, 'same text in another context is untouched' );
	devorba_assert_eq( $en['pd']['']['[opt]label'] ?? null, 'Text comun', 'registered string updated' );
	devorba_assert_eq( $en['pd'][''][ md5( 'Shared text' ) ] ?? null, 'Text comun', 'gettext string updated too' );
	devorba_assert( $named > 0 && $gt > 0, 'fixture ids' );
}

/**
 * The checks behind POST /strings/po (the handler's nonce and capability: test-admin-rest.php).
 */
function test_po_transfer_reads_uploads_with_limits() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	devorba_po_string( 'Known' );
	$po = "msgid \"Known\"\nmsgstr \"Cunoscut\"\n";
	$ok = PoTransfer::read_upload( devorba_po_file( $po ) );
	devorba_assert_eq( $ok['content'] ?? null, $po, 'valid file is read' );
	$f = devorba_po_file( $po );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'error' => UPLOAD_ERR_NO_FILE ) ) )['error'] ?? '', 'po_missing', 'no file error' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'error' => UPLOAD_ERR_INI_SIZE ) ) )['error'] ?? '', 'po_too_large', 'ini size error' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'error' => UPLOAD_ERR_PARTIAL ) ) )['error'] ?? '', 'po_upload_error', 'partial upload' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'size' => PoTransfer::MAX_UPLOAD + 1 ) ) )['error'] ?? '', 'po_too_large', 'declared size over 2 MB' );
	$big         = devorba_po_file( str_repeat( 'a', PoTransfer::MAX_UPLOAD + 1 ) );
	$big['size'] = 10; // A lying size field is not trusted.
	devorba_assert_eq( PoTransfer::read_upload( $big )['error'] ?? '', 'po_too_large', 'real size over 2 MB' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'name' => 'x.php' ) ) )['error'] ?? '', 'po_bad_type', 'wrong extension' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'name' => 'x.po.php' ) ) )['error'] ?? '', 'po_bad_type', 'double extension' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'name' => 'noext' ) ) )['error'] ?? '', 'po_bad_type', 'no extension' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'name' => 'X.PO' ) ) )['content'] ?? null, $po, 'extension is case-insensitive' );
	devorba_assert_eq( PoTransfer::read_upload( devorba_po_file( '<?php echo 1;' ) )['error'] ?? '', 'po_invalid', 'content that is not PO' );
	devorba_assert_eq( PoTransfer::read_upload( devorba_po_file( "msgid \"a\"\nmsgstr \"\xff\xfe\"\n" ) )['error'] ?? '', 'po_invalid', 'invalid UTF-8' );
	devorba_assert_eq( PoTransfer::read_upload( array_merge( $f, array( 'tmp_name' => '/nonexistent/file' ) ) )['error'] ?? '', 'po_upload_error', 'unreadable temp file' );
	devorba_assert_eq( PoTransfer::read_upload( 'x' )['error'] ?? '', 'po_missing', 'not an array' );
	devorba_assert_eq( PoTransfer::read_upload( array( 'tmp_name' => array( 'a' ), 'error' => 0, 'name' => 'a.po' ) )['error'] ?? '', 'po_missing', 'array-valued fields are refused' );

	devorba_assert_eq( PoTransfer::import_content( $po, 'nope', 'en', false )['error'] ?? null, 'po_bad_target', 'unknown domain' );
	devorba_assert_eq( PoTransfer::import_content( $po, 'pd', 'zz', false )['error'] ?? null, 'po_bad_target', 'inactive language is not a target' );
	devorba_assert_eq( PoTransfer::import_content( 'junk', 'pd', 'en', false )['error'] ?? null, 'po_invalid', 'content that is not PO' );
	devorba_assert_eq( PoTransfer::import_content( $po, 'pd', 'EN', false )['updated'] ?? null, 1, 'imported (the language code in any case)' );
	foreach ( glob( sys_get_temp_dir() . '/dvpo*' ) as $tmp ) {
		unlink( $tmp );
	}
}

function test_po_transfer_export_payload() {
	devorba_test_langs();
	$id = devorba_po_string( 'Known' );
	Store::set_translation( $id, 'en', 'Cunoscut' );
	devorba_admin_user( 'administrator' );
	$p = PoTransfer::export_payload( 'pd', 'en' );
	devorba_assert_eq( $p['filename'] ?? null, 'pd-en_US.po', 'file name {domain}-{locale}.po' );
	devorba_assert( 0 === strpos( $p['content_type'], 'text/x-gettext-translation' ), 'content type' );
	devorba_assert( false !== strpos( $p['body'], 'msgstr "Cunoscut"' ), 'body holds the translation' );
	devorba_assert_eq( PoTransfer::export_payload( 'nope', 'en' ), null, 'unknown domain' );
	devorba_assert_eq( PoTransfer::export_payload( 'pd', 'ro' )['filename'] ?? null, 'pd-ro_RO.po', 'the default language can be exported (U7)' );
	devorba_assert_eq( PoTransfer::export_payload( 'pd', 'zz' ), null, 'inactive language' );
	devorba_assert_eq( PoTransfer::target_languages(), array( 'en', 'ru', 'ro' ), 'targets: the active languages, the default one last' );
}

function test_cli_export_and_import() {
	devorba_test_langs();
	$id = devorba_po_string( 'Known' );
	Store::set_translation( $id, 'en', 'Cunoscut' );
	$cmd  = new StringsCommand();
	$file = tempnam( sys_get_temp_dir(), 'dvcli' );

	devorba_assert( isset( $cmd->run_export( array( 'lang' => 'en' ) )['error'] ), 'domain is required' );
	$r = $cmd->run_export( array( 'domain' => 'pd', 'lang' => 'en', 'file' => $file ) );
	devorba_assert_eq( $r['file'] ?? null, $file, 'written to --file' );
	devorba_assert( false !== strpos( (string) file_get_contents( $file ), 'msgstr "Cunoscut"' ), 'file content' );

	Store::set_translation( $id, 'en', '' );
	$r = $cmd->run_import( $file, array( 'domain' => 'pd', 'lang' => 'en' ) );
	devorba_assert_eq( $r['updated'] ?? null, 1, 'imported from the file' );
	devorba_assert_eq( Store::map( 'en' )['pd'][''][ md5( 'Known' ) ] ?? null, 'Cunoscut', 'translation restored' );
	devorba_assert( isset( $cmd->run_import( '/nonexistent.po', array( 'domain' => 'pd', 'lang' => 'en' ) )['error'] ), 'missing file' );
	file_put_contents( $file, 'junk' );
	devorba_assert( isset( $cmd->run_import( $file, array( 'domain' => 'pd', 'lang' => 'en' ) )['error'] ), 'invalid file' );
	file_put_contents( $file, "msgid \"New\"\nmsgstr \"Nou\"\n" );
	$r = $cmd->run_import( $file, array( 'domain' => 'pd', 'lang' => 'en', 'register-unknown' => true ) );
	devorba_assert_eq( $r['registered'] ?? null, 1, '--register-unknown registers' );
	unlink( $file );
}

function test_cli_import_rejects_inactive_language_and_unknown_domain() {
	devorba_test_langs();
	devorba_po_string( 'Known' );
	$cmd  = new StringsCommand();
	$file = tempnam( sys_get_temp_dir(), 'dvcli' );
	file_put_contents( $file, "msgid \"Known\"\nmsgstr \"Cunoscut\"\n" );
	devorba_assert( isset( $cmd->run_import( $file, array( 'domain' => 'pd', 'lang' => 'de' ) )['error'] ), 'inactive language is rejected' );
	devorba_assert( isset( $cmd->run_import( $file, array( 'domain' => 'no-such-domain', 'lang' => 'en' ) )['error'] ), 'domain without strings is rejected' );
	devorba_assert( isset( $cmd->run_import( $file, array( 'domain' => 'no-such-domain', 'lang' => 'en', 'register-unknown' => true ) )['registered'] ), '--register-unknown allows a new domain' );
	devorba_assert( ! isset( $cmd->run_import( $file, array( 'domain' => 'pd', 'lang' => 'en' ) )['error'] ), 'active language and known domain pass' );
	unlink( $file );
}

function test_po_import_kses_registered_msgids() {
	devorba_test_langs();
	$po = "msgid \"Hi <script>alert(1)</script><b>x</b>\"\nmsgstr \"Salut\"\n";
	$r  = Po::import( $po, 'pd', 'en', true, true );
	devorba_assert_eq( $r['registered'], 1, 'registered' );
	devorba_assert_eq( Store::find( 'pd', md5( 'Hi <script>alert(1)</script><b>x</b>' ) ), null, 'unfiltered msgid is not registered' );
	// WordPress 7.2's kses drops the text of a script element too (before: kept as text).
	$filtered = version_compare( get_bloginfo( 'version' ), '7.2', '>=' ) ? 'Hi <b>x</b>' : 'Hi alert(1)<b>x</b>';
	devorba_assert( null !== Store::find( 'pd', md5( $filtered ) ), 'the filtered msgid is registered' );
}

function test_po_parse_without_mbstring_dependency() {
	devorba_assert( null === Po::parse( "msgid \"a\"\nmsgstr \"\xFF\xFE\"\n" ), 'invalid UTF-8 is rejected' );
	devorba_assert( null !== Po::parse( "msgid \"a\"\nmsgstr \"\xC8\x99\"\n" ), 'valid UTF-8 is accepted' );
	devorba_assert( false === strpos( (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/strings/class-po.php' ), 'mb_check_encoding' ), 'no unguarded mbstring call' );
}

function test_po_import_into_default_language() {
	devorba_test_langs();
	devorba_admin_user( 'administrator' );
	Store::register( 'devorba-u7po', md5( 'Contact us' ), 'Contact us' );
	$result = PoTransfer::import_content( "msgid \"Contact us\"\nmsgstr \"Contactați-ne\"\n", 'devorba-u7po', 'ro', false );
	devorba_assert_eq( $result['updated'] ?? null, 1, 'admin PO import into the default language' );
	devorba_assert_eq( PoTransfer::import_content( "msgid \"Contact us\"\nmsgstr \"x\"\n", 'devorba-u7po', 'zz', false )['error'] ?? null, 'po_bad_target', 'inactive language refused' );
	devorba_test_reset_request();
	devorba_test_go( home_url_raw( '/' ) );
	devorba_assert_eq( __( 'Contact us', 'devorba-u7po' ), 'Contactați-ne', 'imported default-language translation shown on /' );
}
