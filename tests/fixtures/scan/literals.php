<?php
// Whitespace, comments and literal forms.
__(
	'Spaced' /* inline */ ,
	// a line comment
	'fx'
);
__( 'Con' . 'cat' . "enated", 'fx' );
__( 'Single \'quoted\' \n and \\ back', 'fx' );
__( "Double \"quoted\"\n\ttab \x41 \101 \u{e9} \$ok", 'fx' );
__( <<<'NOW'
Nowdoc $stays {$raw}\n
NOW
, 'fx' );
__( <<<EOT
    Heredoc line one
      indented\tTab
    EOT
, 'fx' );
\__( 'Fully qualified', 'fx' );
__( 'Other domain', 'other' );
__( "Case\u{e9}" , "fx" );
