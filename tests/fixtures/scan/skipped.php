<?php
// None of these may be found.
$o->__( 'Method', 'fx' );
Foo::__( 'Static', 'fx' );
$o?->_e( 'Nullsafe', 'fx' );
function __( $a, $b ) {}
__( $variable, 'fx' );
__( 'Var domain', $domain );
__( 'No domain' );
__( 'Call ' . get_name(), 'fx' );
__( "Interpolated $name", 'fx' );
__( "Interpolated {$a['b']}", 'fx' );
__( <<<EOT
Heredoc with $var
EOT
, 'fx' );
_x( 'Var context', $ctx, 'fx' );
_n( '%d single', $plural, $n, 'fx' );
__( '', 'fx' );
my__( 'Prefixed name', 'fx' );
// __( 'In a line comment', 'fx' );
/* __( 'In a block comment', 'fx' ); */
$x = '__( "In a string", "fx" )';
