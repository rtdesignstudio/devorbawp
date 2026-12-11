-- Empty WPML tables (real schemas) for the import tests. {prefix} is the table prefix.
-- Used by bin/dev-setup.sh and by tests/wp/test-import-cleanup.php (which drops and recreates them).
CREATE TABLE IF NOT EXISTS {prefix}icl_translations (
  translation_id bigint(20) NOT NULL AUTO_INCREMENT,
  element_type varchar(60) NOT NULL DEFAULT 'post_post',
  element_id bigint(20) DEFAULT NULL,
  trid bigint(20) NOT NULL,
  language_code varchar(7) NOT NULL,
  source_language_code varchar(7) DEFAULT NULL,
  PRIMARY KEY (translation_id),
  UNIQUE KEY trid_lang (trid,language_code),
  UNIQUE KEY el_type_id (element_type,element_id),
  KEY trid (trid)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS {prefix}icl_strings (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  language varchar(7) NOT NULL,
  context varchar(160) NOT NULL,
  name varchar(160) NOT NULL,
  value longtext NOT NULL,
  string_package_id bigint(20) unsigned DEFAULT NULL,
  location bigint(20) unsigned DEFAULT NULL,
  wrap_tag varchar(16) NOT NULL DEFAULT '',
  type varchar(40) NOT NULL DEFAULT 'LINE',
  title varchar(160) DEFAULT NULL,
  status tinyint(4) NOT NULL DEFAULT 0,
  gettext_context text,
  domain_name_context_md5 varchar(32) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS {prefix}icl_string_translations (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  string_id bigint(20) unsigned NOT NULL,
  language varchar(10) NOT NULL,
  status tinyint(4) NOT NULL,
  value longtext,
  mo_string longtext,
  translator_id bigint(20) unsigned DEFAULT NULL,
  translation_service varchar(16) NOT NULL DEFAULT '',
  batch_id int(11) NOT NULL DEFAULT 0,
  translation_date timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY string_language (string_id,language)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS {prefix}icl_languages (
  id int(11) NOT NULL AUTO_INCREMENT,
  code varchar(7) NOT NULL,
  english_name varchar(128) NOT NULL,
  major tinyint(4) NOT NULL DEFAULT 0,
  active tinyint(4) NOT NULL,
  default_locale varchar(35) DEFAULT NULL,
  tag varchar(35) DEFAULT NULL,
  encode_url tinyint(1) NOT NULL DEFAULT 0,
  country varchar(10) DEFAULT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY code (code),
  UNIQUE KEY english_name (english_name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS {prefix}icl_translate_job (
  job_id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  rid bigint(20) unsigned NOT NULL,
  translator_id int(10) unsigned NOT NULL,
  translated tinyint(3) unsigned NOT NULL DEFAULT 0,
  manager_id int(10) unsigned NOT NULL,
  revision int(10) unsigned DEFAULT NULL,
  title varchar(160) DEFAULT NULL,
  deadline_date datetime DEFAULT NULL,
  completed_date datetime DEFAULT NULL,
  editor varchar(16) DEFAULT NULL,
  editor_job_id bigint(20) unsigned DEFAULT NULL,
  edit_timestamp int(10) unsigned DEFAULT NULL,
  automatic tinyint(3) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (job_id),
  KEY rid (rid,translator_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE IF NOT EXISTS {prefix}icl_languages_translations (
  id int(11) NOT NULL AUTO_INCREMENT,
  language_code varchar(7) NOT NULL,
  display_language_code varchar(7) NOT NULL,
  name varchar(255) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY language_code (language_code,display_language_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
