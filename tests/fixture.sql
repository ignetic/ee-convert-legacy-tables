-- Minimal EE-shaped schema for testing Convert Legacy Tables (not real data)
DROP DATABASE IF EXISTS clt_test;
CREATE DATABASE clt_test CHARACTER SET utf8mb3 COLLATE utf8mb3_unicode_ci;
USE clt_test;

CREATE TABLE exp_channels (channel_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, site_id int unsigned NOT NULL DEFAULT 1, channel_name varchar(40) NOT NULL);
INSERT INTO exp_channels VALUES (1,1,'orders'),(2,1,'purchased_items'),(3,1,'products');

CREATE TABLE exp_channel_titles (
  entry_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, site_id int unsigned NOT NULL DEFAULT 1, channel_id int unsigned NOT NULL,
  author_id int unsigned NOT NULL DEFAULT 1, title varchar(200) NOT NULL, url_title varchar(200) NOT NULL DEFAULT '', status varchar(50) NOT NULL DEFAULT 'open',
  entry_date int NOT NULL DEFAULT 0, edit_date int NOT NULL DEFAULT 0, expiration_date int NOT NULL DEFAULT 0);

CREATE TABLE exp_channel_fields (
  field_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, site_id int unsigned DEFAULT 1, field_name varchar(32) NOT NULL, field_label varchar(50) NOT NULL,
  field_type varchar(50) NOT NULL DEFAULT 'text', legacy_field_data char(1) NOT NULL DEFAULT 'n', field_settings text NULL);
INSERT INTO exp_channel_fields (field_id, field_name, field_label, field_type, legacy_field_data, field_settings) VALUES
 (10,'order_total','Order total','cartthrob_price_simple','y','{}'),
 (11,'order_qty','Order qty','text','y','{"field_content_type":"integer"}'),
 (12,'order_note','Order note','text','y','{}'),
 (13,'order_ship_date','Ship date','date','y','{}'),
 (14,'order_code','Order code','text','y','{}'),
 (20,'order_refund_date','Refund date','date','n','{}'),
 (21,'order_processing_notes','Processing notes','cartthrob_order_notes','n','{}'),
 (22,'purchased_discount','Discount','text','n','{}'),
 (23,'product_fluid_bit','Fluid child','text','n','{}'),
 (24,'dupe_field','Dupe','text','n','{}'),
 (30,'product_float','Float price','text','y','{}');

CREATE TABLE exp_channels_channel_fields (channel_id int unsigned NOT NULL, field_id int unsigned NOT NULL, PRIMARY KEY (channel_id, field_id));
INSERT INTO exp_channels_channel_fields VALUES (1,20),(1,21),(2,22);
CREATE TABLE exp_channels_channel_field_groups (channel_id int unsigned NOT NULL, group_id int unsigned NOT NULL, PRIMARY KEY (channel_id, group_id));
INSERT INTO exp_channels_channel_field_groups VALUES (1,1),(3,2);
CREATE TABLE exp_channel_field_groups_fields (field_id int unsigned NOT NULL, group_id int unsigned NOT NULL, PRIMARY KEY (field_id, group_id));
INSERT INTO exp_channel_field_groups_fields VALUES (10,1),(11,1),(12,1),(13,1),(14,1),(23,2),(24,2),(30,2);

CREATE TABLE exp_channel_data (
  entry_id int unsigned NOT NULL PRIMARY KEY, site_id int unsigned NOT NULL DEFAULT 1, channel_id int unsigned NOT NULL,
  field_id_10 decimal(12,4) DEFAULT NULL, field_ft_10 tinytext,
  field_id_11 int(10) unsigned DEFAULT NULL, field_ft_11 tinytext,
  field_id_12 text, field_ft_12 tinytext,
  field_id_13 bigint(10) DEFAULT 0, field_dt_13 varchar(50) DEFAULT NULL, field_ft_13 tinytext,
  field_id_14 varchar(255) NOT NULL DEFAULT '', field_ft_14 tinytext,
  field_id_30 float DEFAULT NULL, field_ft_30 tinytext
) ENGINE=InnoDB ROW_FORMAT=COMPRESSED;

-- entries 1-4 orders, 5-6 purchased items, 7 product
INSERT INTO exp_channel_titles (entry_id, channel_id, title, entry_date) VALUES
 (1,1,'Order 1',1700000000),(2,1,'Order 2',1700000100),(3,1,'Order 3',1700000200),(4,1,'Order 4',1700000300),
 (5,2,'Item 1',1700000000),(6,2,'Item 2',1700000100),(7,3,'Product 1',1700000000);
INSERT INTO exp_channel_data VALUES
 (1,1,1, 12.1000,'none', 0,'none', 'O''Brien "quoted"\nline2','xhtml', 1700000500,'Europe/London','none', 'A-1','none', 1.5,'none'),
 (2,1,1, 99999999.9999,'none', 5,'none', '0','none', 0,NULL,'none', '','none', NULL,NULL),
 (3,1,1, 0.0000,'none', NULL,NULL, '',NULL, NULL,NULL,NULL, 'x',NULL, 2.25,'none'),
 (4,1,1, 3.3333,NULL, 7,NULL, 'note with null ft',NULL, 1700000999,'UTC',NULL, 'B','none', NULL,NULL),
 (5,1,2, NULL,NULL, NULL,NULL, NULL,NULL, 0,NULL,NULL, '',NULL, NULL,NULL),
 (6,1,2, NULL,NULL, NULL,NULL, 'j',NULL, 0,NULL,NULL, '',NULL, NULL,NULL),
 (7,1,3, NULL,NULL, NULL,NULL, NULL,NULL, 0,NULL,NULL, '',NULL, 9.75,'none');

-- per-field tables as EE creates them
CREATE TABLE exp_channel_data_field_20 (id int(10) unsigned NOT NULL AUTO_INCREMENT, entry_id int(10) unsigned NOT NULL,
  field_id_20 bigint(10) DEFAULT 0, field_dt_20 varchar(50) DEFAULT NULL, field_ft_20 tinytext, PRIMARY KEY (id), KEY entry_id (entry_id));
INSERT INTO exp_channel_data_field_20 (entry_id, field_id_20, field_dt_20, field_ft_20) VALUES (1,1701000000,'Europe/London','none'),(2,0,NULL,'none'),(3,1701000300,NULL,NULL),(99,1701999999,'UTC','none');

CREATE TABLE exp_channel_data_field_21 (id int(10) unsigned NOT NULL AUTO_INCREMENT, entry_id int(10) unsigned NOT NULL,
  field_id_21 mediumtext, field_ft_21 tinytext, PRIMARY KEY (id), KEY entry_id (entry_id));
INSERT INTO exp_channel_data_field_21 (entry_id, field_id_21, field_ft_21) VALUES (1, REPEAT('long note ', 7000),'none'),(4,'','none');

CREATE TABLE exp_channel_data_field_22 (id int(10) unsigned NOT NULL AUTO_INCREMENT, entry_id int(10) unsigned NOT NULL,
  field_id_22 text, field_ft_22 tinytext, PRIMARY KEY (id), KEY entry_id (entry_id));
INSERT INTO exp_channel_data_field_22 (entry_id, field_id_22, field_ft_22) VALUES (5,'10%','none'),(6,'0','none');

CREATE TABLE exp_channel_data_field_23 (id int(10) unsigned NOT NULL AUTO_INCREMENT, entry_id int(10) unsigned NOT NULL,
  field_id_23 text, field_ft_23 tinytext, PRIMARY KEY (id), KEY entry_id (entry_id));
INSERT INTO exp_channel_data_field_23 (entry_id, field_id_23, field_ft_23) VALUES (0,'fluid child value','none');

CREATE TABLE exp_channel_data_field_24 (id int(10) unsigned NOT NULL AUTO_INCREMENT, entry_id int(10) unsigned NOT NULL,
  field_id_24 text, field_ft_24 tinytext, PRIMARY KEY (id), KEY entry_id (entry_id));
INSERT INTO exp_channel_data_field_24 (entry_id, field_id_24, field_ft_24) VALUES (7,'a','none'),(7,'b','none');

CREATE TABLE exp_fluid_field_data (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, fluid_field_id int unsigned NOT NULL, entry_id int unsigned NOT NULL, field_id int unsigned NOT NULL, field_data_id int unsigned NOT NULL, `order` int unsigned NOT NULL DEFAULT 0);
INSERT INTO exp_fluid_field_data (fluid_field_id, entry_id, field_id, field_data_id) VALUES (99, 7, 23, 1);

-- members (m_ prefix)
CREATE TABLE exp_member_fields (m_field_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, m_field_name varchar(32) NOT NULL, m_field_label varchar(50) NOT NULL, m_field_type varchar(12) NOT NULL DEFAULT 'text', m_legacy_field_data char(1) NOT NULL DEFAULT 'n');
INSERT INTO exp_member_fields VALUES (1,'member_phone','Phone','text','y');
CREATE TABLE exp_member_data (member_id int unsigned NOT NULL PRIMARY KEY, m_field_id_1 varchar(100) DEFAULT NULL, m_field_ft_1 tinytext);
INSERT INTO exp_member_data VALUES (1,'0123','none'),(2,NULL,NULL),(3,'','none');

-- EE 6.4+ legacy flags (site 0); 'n' means EE ignores legacy columns
CREATE TABLE exp_config (config_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, site_id int unsigned NOT NULL DEFAULT 0, `key` varchar(64) NOT NULL, value text);
INSERT INTO exp_config (site_id, `key`, value) VALUES (0,'legacy_channel_data','y'),(0,'legacy_member_data','n');

-- field groups / category groups (for picking fields by group)
CREATE TABLE exp_field_groups (group_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, site_id int unsigned DEFAULT 1, group_name varchar(50) NOT NULL, short_name varchar(50) NOT NULL DEFAULT '');
INSERT INTO exp_field_groups VALUES (1,1,'Order fields','order_fields'),(2,1,'Product fields','product_fields');
ALTER TABLE exp_channels ADD channel_title varchar(100) NOT NULL DEFAULT '';
UPDATE exp_channels SET channel_title = CONCAT(UCASE(LEFT(channel_name,1)), SUBSTRING(channel_name,2));
CREATE TABLE exp_category_groups (group_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, group_name varchar(50) NOT NULL);
INSERT INTO exp_category_groups VALUES (1,'Brands');
CREATE TABLE exp_category_fields (field_id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, group_id int unsigned NOT NULL, field_name varchar(32) NOT NULL, field_label varchar(50) NOT NULL, field_type varchar(12) NOT NULL DEFAULT 'text', legacy_field_data char(1) NOT NULL DEFAULT 'n');
INSERT INTO exp_category_fields VALUES (1,1,'brand_logo','Logo','text','n'),(2,1,'brand_url','URL','text','n');
