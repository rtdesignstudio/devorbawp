<?php
require_once __DIR__ . '/../../includes/autoload.php';

use DeVorba\Config\Reader;

$fix = __DIR__ . '/../fixtures';
$r   = Reader::parse( file_get_contents( $fix . '/theme-config.xml' ) );
devorba_assert_eq( $r['post_types']['act_local'], 0, 'translate=0 kept' );
devorba_assert_eq( $r['post_types']['serviciu'], 1, 'translate=1' );
devorba_assert_eq( $r['taxonomies']['localitate'], 1, 'taxonomy translate=1' );
devorba_assert_eq( $r['custom_fields']['_yoast_wpseo_title'], 'translate', 'action translate' );
devorba_assert_eq( $r['custom_fields']['coords'], 'copy', 'action copy' );
devorba_assert_eq( $r['custom_fields']['subtitle'], 'copy_once', 'action copy-once maps to copy_once' );
devorba_assert_eq( $r['custom_fields']['legacy_flag'], 'ignore', 'action ignore' );
devorba_assert_eq( $r['admin_texts']['theme_opts'], array( 'phone' => true ), 'nested admin text key' );
devorba_assert_eq( $r['admin_texts']['deep_opts'], array( 'level1' => array( 'level2' => true ), 'item_*' => true ), 'deep nesting and wildcard names kept' );
devorba_assert( isset( $r['admin_texts']['theme_mods_mytheme']['mytheme_contact_hours'] ), 'theme admin key present' );
devorba_assert( ! isset( $r['shortcodes'] ) && count( $r ) === 4, 'unused elements ignored' );

$p = Reader::parse( file_get_contents( $fix . '/plugin-config.xml' ) );
devorba_assert_eq( $p['post_types']['book'], 1, 'translate=2 counts as translated' );
devorba_assert( ! isset( $p['custom_fields']['weird_field'] ), 'unknown action skipped' );
devorba_assert_eq( $p['custom_fields']['_yoast_wpseo_meta-robots-noindex'], 'copy_once', 'copy_once spelling accepted' );

$empty = array( 'post_types' => array(), 'taxonomies' => array(), 'custom_fields' => array(), 'admin_texts' => array() );
devorba_assert_eq( Reader::parse( '<not-xml' ), $empty, 'broken XML yields empty, no warning' );
devorba_assert_eq( Reader::parse( '' ), $empty, 'empty string yields empty' );
devorba_assert_eq( Reader::parse( '<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><wpml-config><custom-fields><custom-field action="copy">&e;</custom-field></custom-fields></wpml-config>' )['custom_fields'], array(), 'external entities are not expanded' );
