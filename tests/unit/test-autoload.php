<?php
require_once __DIR__ . '/../../includes/autoload.php';

devorba_assert_eq( \DeVorba\autoload_path( 'DeVorba\\Core\\FieldModes' ), DEVORBA_TEST_ROOT . '/includes/core/class-field-modes.php', 'CamelCase class maps to kebab file' );
devorba_assert_eq( \DeVorba\autoload_path( 'DeVorba\\Compat\\Wpml\\Module' ), DEVORBA_TEST_ROOT . '/includes/compat/wpml/class-module.php', 'nested namespace maps to folders' );
devorba_assert_eq( \DeVorba\autoload_path( 'DeVorba\\Plugin' ), DEVORBA_TEST_ROOT . '/includes/class-plugin.php', 'root namespace class maps to includes/' );
devorba_assert_eq( \DeVorba\autoload_path( 'Other\\Thing' ), null, 'foreign namespace ignored' );
