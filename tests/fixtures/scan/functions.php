<?php
// Fixture for the string scanner. Lines are asserted by the unit tests: do not reflow.
__( 'Plain', 'fx' );
_e( 'Echoed', 'fx' );
esc_html__( 'Escaped html', 'fx' );
esc_html_e( 'Escaped html echoed', 'fx' );
esc_attr__( 'Escaped attr', 'fx' );
esc_attr_e( 'Escaped attr echoed', 'fx' );
_x( 'Contextual', 'ctx a', 'fx' );
_ex( 'Contextual echoed', 'ctx b', 'fx' );
esc_html_x( 'Contextual html', 'ctx c', 'fx' );
esc_attr_x( 'Contextual attr', 'ctx d', 'fx' );
_n( '%d item', '%d items', $count, 'fx' );
_n_noop( '%d noop', '%d noops', 'fx' );
_nx( '%d thing', '%d things', $count, 'ctx e', 'fx' );
_nx_noop( '%d nx noop', '%d nx noops', 'ctx f', 'fx' );
