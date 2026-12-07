<?php
// Tests for Convert Legacy Tables against a THROWAWAY MariaDB/MySQL server.
// It drops and recreates a database named clt_test on that server, so never point it at a real one.
//
//   mkdir -p /tmp/clt-test/data && mariadb-install-db --no-defaults --datadir=/tmp/clt-test/data --auth-root-authentication-method=normal
//   mariadbd --no-defaults --datadir=/tmp/clt-test/data --socket=/tmp/clt-test/m.sock --skip-networking &
//   CLT_TEST_SOCKET=/tmp/clt-test/m.sock php tests/run.php
require __DIR__.'/../convert_legacy_tables/libraries/Clt_tidy.php';
require __DIR__.'/../convert_legacy_tables/libraries/Clt_converter.php';
require __DIR__.'/../convert_legacy_tables/libraries/Clt_views.php';

$sock = getenv('CLT_TEST_SOCKET');
if ( ! $sock) { fwrite(STDERR, "Set CLT_TEST_SOCKET to a throwaway server's socket (see the top of this file).\n"); exit(2); }
shell_exec('mariadb -S '.$sock.' -uroot < '.__DIR__.'/fixture.sql');
$pdo = new PDO("mysql:unix_socket={$sock};dbname=clt_test;charset=utf8", 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$clt = new Clt_converter($pdo, 'exp_', 'utf8mb3', 'utf8mb3_unicode_ci');
$changes = 0;
$clt->setAfterChange(function () use (&$changes) { $changes++; });
$views = new Clt_views($clt, $pdo);

$pass = 0; $fail = 0;
function ok($cond, $msg) { global $pass, $fail; if ($cond) { $pass++; echo "  ok   $msg\n"; } else { $fail++; echo "  FAIL $msg\n"; } }
function col($pdo, $table, $col) { $r = $pdo->query("SHOW FULL COLUMNS FROM `$table` LIKE '$col'")->fetch(PDO::FETCH_ASSOC); return $r ? $r : null; }
function str($v) { return $v === null ? null : (string) $v; }
function all($pdo, $sql) { return array_map(function ($r) { return array_map('str', $r); }, $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC)); }
function val($pdo, $sql) { $v = $pdo->query($sql)->fetchColumn(); return $v === false ? false : str($v); }
function throws($fn) { try { $fn(); return false; } catch (Exception $e) { return $e->getMessage(); } }

$orig = all($pdo, 'SELECT entry_id, field_id_10, field_ft_10, field_id_11, field_id_12, field_ft_12, field_id_13, field_dt_13, field_id_14, field_id_30 FROM exp_channel_data ORDER BY entry_id');

echo "View before any move\n";
$views->create('v_orders', array('orders'));
$v = all($pdo, 'SELECT * FROM v_orders ORDER BY entry_id');
ok(count($v) === 4, 'v_orders has one row per order (4)');
ok($v[0]['order_total'] === '12.1000' && $v[0]['order_refund_date'] === '1701000000' && strlen($v[0]['order_processing_notes']) === 70000, 'legacy + table fields both readable in the view');
ok($v[0]['order_ship_date_at'] !== null && $v[1]['order_ship_date_at'] === null, 'date _at column, 0 -> NULL');

echo "Dry run legacy -> table (decimal field 10)\n";
$p = $clt->plan('channels', 10, Clt_converter::TO_TABLE);
ok($p['ok'] && $p['rows_to_copy'] === 4, 'plan ok, 4 rows to copy (0.0000 kept)');
ok(col($pdo, 'exp_channel_data', 'field_id_10') !== null, 'dry run changed nothing');

echo "Convert legacy -> table: 10 decimal, 11 int, 12 text, 13 date, 14 varchar NOT NULL, 30 float\n";
foreach (array(10, 11, 12, 13, 14, 30) as $id) {
	$r = $clt->convert('channels', $id, Clt_converter::TO_TABLE, TRUE);
	ok( ! empty($r['backup_table']) && strpos($r['backup_table'], 'clt_') === 0 && strlen($r['backup_table']) <= 64, "field $id converted, backup {$r['backup_table']}");
}
ok(col($pdo, 'exp_channel_data_field_10', 'field_id_10')['Type'] === 'decimal(12,4)', 'decimal(12,4) preserved');
ok(col($pdo, 'exp_channel_data_field_11', 'field_id_11')['Type'] === 'int(10) unsigned', 'int(10) unsigned preserved');
ok(col($pdo, 'exp_channel_data_field_13', 'field_id_13')['Type'] === 'bigint(10)' && col($pdo, 'exp_channel_data_field_13', 'field_id_13')['Default'] === '0', 'bigint(10) DEFAULT 0 preserved');
ok(col($pdo, 'exp_channel_data_field_13', 'field_dt_13')['Type'] === 'varchar(50)', 'field_dt varchar(50) preserved');
ok(col($pdo, 'exp_channel_data_field_14', 'field_id_14')['Type'] === 'varchar(255)' && col($pdo, 'exp_channel_data_field_14', 'field_id_14')['Null'] === 'NO', 'varchar(255) NOT NULL preserved');
ok(col($pdo, 'exp_channel_data_field_30', 'field_id_30')['Type'] === 'float', 'float preserved');
ok(val($pdo, "SELECT field_id_10 FROM exp_channel_data_field_10 WHERE entry_id=2") === '99999999.9999', 'decimal value exact (no rounding)');
ok(val($pdo, "SELECT field_id_10 FROM exp_channel_data_field_10 WHERE entry_id=3") === '0.0000', 'decimal 0 kept');
ok(val($pdo, "SELECT field_id_11 FROM exp_channel_data_field_11 WHERE entry_id=1") === '0', 'int 0 kept (old filter dropped it)');
ok(val($pdo, "SELECT field_id_12 FROM exp_channel_data_field_12 WHERE entry_id=2") === '0', "text '0' kept");
ok(val($pdo, "SELECT field_id_12 FROM exp_channel_data_field_12 WHERE entry_id=4") === 'note with null ft', 'row with NULL format kept (old filter dropped it)');
ok(val($pdo, "SELECT field_id_12 FROM exp_channel_data_field_12 WHERE entry_id=3") === '', "empty '' row copied for an entry whose channel uses the field (as EE stores it)");
ok((int) val($pdo, "SELECT COUNT(*) FROM exp_channel_data_field_12 WHERE entry_id=5") === 0, 'NULL row of a channel not using the field skipped');
ok(val($pdo, "SELECT field_id_12 FROM exp_channel_data_field_12 WHERE entry_id=6") === 'j', 'stray data in a channel not using the field still copied');
ok(val($pdo, "SELECT field_dt_13 FROM exp_channel_data_field_13 WHERE entry_id=1") === 'Europe/London', 'field_dt copied (old code lost it)');
ok(val($pdo, "SELECT field_id_12 FROM exp_channel_data_field_12 WHERE entry_id=1") === "O'Brien \"quoted\"\nline2", 'quotes/newlines intact');
ok(col($pdo, 'exp_channel_data', 'field_id_13') === null && col($pdo, 'exp_channel_data', 'field_dt_13') === null, 'legacy columns dropped');
ok(val($pdo, "SELECT legacy_field_data FROM exp_channel_fields WHERE field_id=13") === 'n', 'flag set n');
ok(val($pdo, "SELECT ROW_FORMAT FROM information_schema.TABLES WHERE TABLE_SCHEMA='clt_test' AND TABLE_NAME='exp_channel_data'") === 'Compressed', 'channel_data still COMPRESSED');
ok($changes > 0, 'after_change callback fired');

echo "Views refresh after storage change\n";
ok(throws(function () use ($pdo) { $pdo->query('SELECT * FROM v_orders')->fetchAll(); }) !== false, 'stale view breaks once columns move (why refresh exists)');
$res = $views->refresh();
ok($res['v_orders'] === null, 'refresh rebuilt v_orders');
$v = all($pdo, 'SELECT * FROM v_orders ORDER BY entry_id');
ok($v[0]['order_total'] === '12.1000' && $v[0]['order_ship_date'] === '1700000500', 'view values unchanged after move');

echo "Round trip back to legacy (table -> legacy) for the same fields\n";
foreach (array(10, 11, 12, 13, 14, 30) as $id) {
	$p = $clt->plan('channels', $id, Clt_converter::TO_LEGACY);
	ok($p['ok'], "plan to_legacy $id ok");
	$clt->convert('channels', $id, Clt_converter::TO_LEGACY, FALSE);
}
$back = all($pdo, 'SELECT entry_id, field_id_10, field_ft_10, field_id_11, field_id_12, field_ft_12, field_id_13, field_dt_13, field_id_14, field_id_30 FROM exp_channel_data ORDER BY entry_id');
// rows that were empty come back NULL instead of '' / 0 defaults: compare only rows that had data
$diff = 0;
foreach ($orig as $i => $row) foreach ($row as $k => $vv) {
	$b = $back[$i][$k];
	if ($vv !== $b && ! ($b === null && ($vv === '' || $vv === '0' || $vv === null)) && ! ($vv === null && $b === '0' && $k === 'field_id_13')) { $diff++; echo "    diff entry {$row['entry_id']} $k: ".var_export($vv, true).' -> '.var_export($b, true)."\n"; }
}
ok($diff === 0, 'round trip: every value with data identical');
ok(col($pdo, 'exp_channel_data', 'field_id_10')['Type'] === 'decimal(12,4)', 'decimal(12,4) back in legacy');

echo "Table -> legacy: date field 20 (bigint + dt, orphan row), mediumtext 21, text 22\n";
$p = $clt->plan('channels', 20, Clt_converter::TO_LEGACY, TRUE);
ok($p['ok'] && count($p['warnings']) === 1 && strpos($p['warnings'][0], '1 rows belong') === 0, 'orphan row (entry 99) warned, not an error with backup');
$p2 = $clt->plan('channels', 20, Clt_converter::TO_LEGACY, FALSE);
ok( ! $p2['ok'], 'orphan row is an error without backup');
$r20 = $clt->convert('channels', 20, Clt_converter::TO_LEGACY, TRUE);
$clt->convert('channels', 21, Clt_converter::TO_LEGACY, TRUE);
$r22 = $clt->convert('channels', 22, Clt_converter::TO_LEGACY, TRUE);
$c = col($pdo, 'exp_channel_data', 'field_id_20');
ok($c['Type'] === 'bigint(10)' && $c['Default'] === '0' && $c['Null'] === 'YES', 'bigint(10) DEFAULT 0, nullable, in legacy');
ok(col($pdo, 'exp_channel_data', 'field_dt_20')['Type'] === 'varchar(50)', 'field_dt_20 varchar(50) created in legacy');
ok(col($pdo, 'exp_channel_data', 'field_id_21')['Type'] === 'mediumtext', 'mediumtext preserved');
ok(val($pdo, 'SELECT field_dt_20 FROM exp_channel_data WHERE entry_id=1') === 'Europe/London' && val($pdo, 'SELECT field_id_20 FROM exp_channel_data WHERE entry_id=2') === '0', 'dt copied, 0 kept');
ok(strlen(val($pdo, 'SELECT field_id_21 FROM exp_channel_data WHERE entry_id=1')) === 70000, 'mediumtext 70k chars intact');
ok( ! $clt->tableExists('exp_channel_data_field_20') && $clt->tableExists($r20['backup_table']), 'table renamed to backup');
ok((int) val($pdo, "SELECT COUNT(*) FROM `{$r20['backup_table']}` WHERE entry_id=99") === 1, 'orphan row kept in backup');
ok(val($pdo, 'SELECT legacy_field_data FROM exp_channel_fields WHERE field_id=20') === 'y', 'flag set y');

echo "Guards\n";
$p = $clt->plan('channels', 23, Clt_converter::TO_LEGACY);
ok( ! $p['ok'] && strpos(implode(' ', $p['errors']), 'Fluid') !== false, 'fluid-used field refused (server side)');
ok(throws(function () use ($clt) { $clt->convert('channels', 23, Clt_converter::TO_LEGACY); }) !== false, 'convert() refuses it too');
$p = $clt->plan('channels', 24, Clt_converter::TO_LEGACY);
ok( ! $p['ok'] && strpos(implode(' ', $p['errors']), 'more than one row') !== false, 'duplicate rows per entry refused');
$p = $clt->plan('channels', 999, Clt_converter::TO_TABLE);
ok( ! $p['ok'], 'unknown field refused');
$p = $clt->plan('channels', '12 OR 1=1', Clt_converter::TO_TABLE);
ok($p['field_id'] === 12, 'field id cast to int');
$p = $clt->plan('channels', 20, Clt_converter::TO_LEGACY);
ok( ! $p['ok'], 'already-legacy field refused for to_legacy');

echo "Restore: changed-rows detection and both directions\n";
$pdo->exec("UPDATE exp_channel_data SET field_id_22='edited after move' WHERE entry_id=5");
$b = all($pdo, "SELECT * FROM exp_convert_legacy_tables_backups WHERE backup_table='{$r22['backup_table']}'")[0];
$rp = $clt->restorePlan($b['backup_id']);
ok($rp['ok'] && $rp['changed'] === 1, 'restore plan sees 1 changed row');
ok(throws(function () use ($clt, $b) { $clt->restore($b['backup_id']); }) !== false, 'restore refuses without force');
$clt->restore($b['backup_id'], TRUE);
ok($clt->tableExists('exp_channel_data_field_22') && col($pdo, 'exp_channel_data', 'field_id_22') === null, 'to_legacy backup restored: table back, legacy columns gone');
ok(val($pdo, 'SELECT legacy_field_data FROM exp_channel_fields WHERE field_id=22') === 'n', 'flag back to n');

$r = $clt->convert('channels', 12, Clt_converter::TO_TABLE, TRUE);
$b = all($pdo, "SELECT * FROM exp_convert_legacy_tables_backups WHERE backup_table='{$r['backup_table']}'")[0];
$rp = $clt->restorePlan($b['backup_id']);
ok($rp['ok'] && $rp['changed'] === 0, 'to_table backup: restore plan, 0 changed');
$clt->restore($b['backup_id']);
ok(col($pdo, 'exp_channel_data', 'field_id_12')['Type'] === 'text' && ! $clt->tableExists('exp_channel_data_field_12') && ! $clt->tableExists($b['backup_table']), 'to_table backup restored: legacy columns back, table + backup dropped');
ok(val($pdo, 'SELECT field_id_12 FROM exp_channel_data WHERE entry_id=4') === 'note with null ft', 'restored value intact');

echo "Backups list / drop\n";
$list = $clt->backups();
$pdo->exec('CREATE TABLE clt_20200101_000000_stray (x int)');
$list = $clt->backups();
ok(in_array('clt_20200101_000000_stray', $list['unregistered'], TRUE), 'unregistered clt_ table listed');
$clt->dropUnregistered('clt_20200101_000000_stray');
ok(throws(function () use ($clt) { $clt->dropUnregistered('exp_channel_data'); }) !== false, 'dropUnregistered refuses a non-backup table');
$before = count($list['backups']);
$clt->dropBackup($list['backups'][0]['backup_id']);
ok(count($clt->backups()['backups']) === $before - 1, 'drop backup removes table + registry row');

echo "Members (m_ prefix)\n";
$clt->convert('members', 1, Clt_converter::TO_TABLE, TRUE);
ok(val($pdo, 'SELECT m_field_id_1 FROM exp_member_data_field_1 WHERE member_id=1') === '0123' && val($pdo, 'SELECT m_legacy_field_data FROM exp_member_fields') === 'n', 'member field moved, flag updated');
$clt->convert('members', 1, Clt_converter::TO_LEGACY, FALSE);
ok(val($pdo, 'SELECT m_field_id_1 FROM exp_member_data WHERE member_id=1') === '0123', 'member field back');

echo "Views: validation, refresh after everything\n";
ok(throws(function () use ($views) { $views->sql('exp_bad', array('orders')); }) !== false, 'view in exp_ namespace refused');
ok(throws(function () use ($views) { $views->sql('v; drop', array('orders')); }) !== false, 'bad view name refused');
ok(throws(function () use ($views) { $views->sql('v_x', array('nope')); }) !== false, 'unknown channel refused');
$views->create('v_purchased_items', array('purchased_items'));
$res = $views->refresh();
ok(count(array_filter($res)) === 0, 'all views refresh cleanly');
$v = all($pdo, 'SELECT * FROM v_purchased_items ORDER BY entry_id');
ok(count($v) === 2 && $v[0]['purchased_discount'] === '10%', 'v_purchased_items reads table field');
ok(strpos(val($pdo, "SELECT SECURITY_TYPE FROM information_schema.VIEWS WHERE TABLE_NAME='v_orders'"), 'INVOKER') === 0, 'view is SQL SECURITY INVOKER');


echo "Catch-up: a write to the old storage during the flag switch is not lost\n";
$pdo->exec("INSERT INTO exp_channel_titles (entry_id, channel_id, title) VALUES (8,1,'Order 8'),(9,1,'Order 9')");
$pdo->exec("INSERT INTO exp_channel_data (entry_id, channel_id) VALUES (8,1),(9,1)");
$fired = false;
$clt->setAfterChange(function ($type, $id) use ($pdo, &$fired) {
	if ( ! $fired) { $fired = true; $pdo->exec("UPDATE exp_channel_data SET field_id_14='LATE', field_ft_14='none' WHERE entry_id=8"); }
});
$clt->convert('channels', 14, Clt_converter::TO_TABLE, FALSE);
ok(val($pdo, 'SELECT field_id_14 FROM exp_channel_data_field_14 WHERE entry_id=8') === 'LATE', 'to_table catch-up copied the late write');
$fired = false;
$clt->setAfterChange(function ($type, $id) use ($pdo, &$fired) {
	if ( ! $fired) { $fired = true; $pdo->exec("INSERT INTO exp_channel_data_field_14 (entry_id, field_id_14, field_ft_14) VALUES (9,'LATE9','none')"); }
});
$clt->convert('channels', 14, Clt_converter::TO_LEGACY, FALSE);
ok(val($pdo, 'SELECT field_id_14 FROM exp_channel_data WHERE entry_id=9') === 'LATE9', 'to_legacy catch-up copied the late write');
$clt->setAfterChange(null);


echo "Catch-up on a DEFAULT 0 date column (to_legacy)\n";
$pdo->exec("INSERT INTO exp_channel_titles (entry_id, channel_id, title) VALUES (10,1,'Order 10')");
$pdo->exec("INSERT INTO exp_channel_data (entry_id, channel_id) VALUES (10,1)");
$fired = false;
$clt->setAfterChange(function ($type, $id) use ($pdo, &$fired) {
	if ( ! $fired) { $fired = true; $pdo->exec("INSERT INTO exp_channel_data_field_22 (entry_id, field_id_22, field_ft_22) VALUES (10,'LATE10','none')"); }
});
$clt->convert('channels', 22, Clt_converter::TO_LEGACY, FALSE);
ok(val($pdo, 'SELECT field_id_22 FROM exp_channel_data WHERE entry_id=10') === 'LATE10', 'text field late write caught');
$clt->setAfterChange(null);
$clt->convert('channels', 20, Clt_converter::TO_TABLE, FALSE);
$fired = false;
$clt->setAfterChange(function ($type, $id) use ($pdo, &$fired) {
	if ( ! $fired) { $fired = true; $pdo->exec("INSERT INTO exp_channel_data_field_20 (entry_id, field_id_20, field_dt_20, field_ft_20) VALUES (10,1702000000,'UTC','none')"); }
});
$clt->convert('channels', 20, Clt_converter::TO_LEGACY, FALSE);
ok(val($pdo, 'SELECT field_id_20 FROM exp_channel_data WHERE entry_id=10') === '1702000000' && val($pdo, 'SELECT field_dt_20 FROM exp_channel_data WHERE entry_id=10') === 'UTC', 'date (DEFAULT 0) late write caught, dt too');
$clt->setAfterChange(null);


echo "EE legacy_<table> config flag\n";
ok(val($pdo, "SELECT value FROM exp_config WHERE `key`='legacy_member_data'") === 'y', 'member flag is y (member field is legacy after the earlier round trip)');
$clt->convert('members', 1, Clt_converter::TO_TABLE, FALSE);
ok(val($pdo, "SELECT value FROM exp_config WHERE `key`='legacy_member_data'") === 'n', 'set to n once no member field is legacy');
$clt->convert('members', 1, Clt_converter::TO_LEGACY, FALSE);
ok(val($pdo, "SELECT value FROM exp_config WHERE `key`='legacy_member_data'") === 'y', 'set to y when a member field moves to legacy');
$pdo->exec("UPDATE exp_channel_fields SET legacy_field_data='n'");
$pdo->exec("UPDATE exp_channel_fields SET legacy_field_data='y' WHERE field_id IN (10,11,12,13,14,20,21,30)");
$pdo->exec("DELETE FROM exp_config WHERE `key`='legacy_category_field_data'");


echo "Pick fields by channel / group\n";
ok($clt->groupFieldIds('channels', array('order_fields')) === array(10, 11, 12, 13, 14), 'field group by short name');
ok($clt->groupFieldIds('channels', array('Product fields', '1')) === array(10, 11, 12, 13, 14, 23, 24, 30), 'by group name + id, merged');
ok(throws(function () use ($clt) { $clt->groupFieldIds('channels', array('nope')); }) !== false, 'unknown group refused');
ok($clt->groupFieldIds('categories', array('Brands')) === array(1, 2), 'category group');
ok(throws(function () use ($clt) { $clt->groupFieldIds('members', array('1')); }) !== false, 'members have no groups');
ok($clt->channelFieldIds(array('orders')) === array(10, 11, 12, 13, 14, 20, 21), 'channel fields (direct + via group)');
$g = $clt->groups('channels');
ok($g[1] === 'Order fields (order_fields)' && count($clt->channels()) === 3, 'group and channel lists for the pickers');

echo "Rollback: a failed verification leaves nothing behind\n";
class Clt_broken extends Clt_converter {
	protected function verifyToTable(array $n, $has, $same, $inserted) { throw new RuntimeException('simulated verify failure'); }
}
$broken = new Clt_broken($pdo);
$msg = throws(function () use ($broken) { $broken->convert('channels', 30, Clt_converter::TO_TABLE, TRUE); });
ok($msg !== false && strpos($msg, 'simulated') !== false, 'convert threw');
ok( ! $broken->tableExists('exp_channel_data_field_30') && col($pdo, 'exp_channel_data', 'field_id_30') !== null && val($pdo, 'SELECT legacy_field_data FROM exp_channel_fields WHERE field_id=30') === 'y', 'created table dropped, legacy column and flag untouched');

echo "Skip stray rows (fresh fixture)\n";
shell_exec('mariadb -S '.$sock.' -uroot < '.__DIR__.'/fixture.sql');
$pdo = new PDO("mysql:unix_socket={$sock};dbname=clt_test;charset=utf8", 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$clt = new Clt_converter($pdo, 'exp_', 'utf8mb3', 'utf8mb3_unicode_ci');
// orphan: channel_data row of an orders entry with no channel_titles row
$pdo->exec("INSERT INTO exp_channel_data (entry_id, site_id, channel_id, field_id_12, field_id_13, field_id_14) VALUES (8,1,1,'orphan note',1700000777,'o')");
// field 13 (bigint DEFAULT 0): entries 5,6,7 belong to channels not using it and hold 0
$p = $clt->plan('channels', 13, Clt_converter::TO_TABLE, TRUE, TRUE);
ok($p['ok'] && $p['skip_stray'] && $p['rows_to_copy'] === 3, 'skip-stray plan: 3 order rows to copy (entry 3 is NULL)');
ok($p['skipped_stray'] === 3 && $p['skipped_orphans'] === 1, 'counts 3 stray and 1 orphan rows');
ok((bool) preg_grep('/3 stray rows .* skipped \(kept in the clt_ backup\)/', $p['info']) && (bool) preg_grep('/1 orphan rows/', $p['info']), 'dry run says stray and orphan rows are skipped and kept in the backup');
$p0 = $clt->plan('channels', 13, Clt_converter::TO_TABLE, TRUE);
ok($p0['rows_to_copy'] === 7 && (bool) preg_grep('/stray data.*copied too/', $p0['warnings']), 'default still copies stray rows');
$p = $clt->plan('channels', 13, Clt_converter::TO_TABLE, FALSE, TRUE);
ok( ! $p['ok'] && (bool) preg_grep('/needs a backup/', $p['errors']), 'skip-stray without a backup refused');
$p = $clt->plan('channels', 13, Clt_converter::TO_LEGACY, TRUE, TRUE);
ok($p['skip_stray'] === false, 'skip-stray ignored for to_legacy');
$r = $clt->convert('channels', 13, Clt_converter::TO_TABLE, TRUE, TRUE);
ok(all($pdo, 'SELECT entry_id FROM exp_channel_data_field_13 ORDER BY entry_id') === array(array('entry_id' => '1'), array('entry_id' => '2'), array('entry_id' => '4')), 'only order entries copied (verify passed with stray rows left out)');
ok((int) val($pdo, 'SELECT COUNT(*) FROM `'.$r['backup_table'].'`') === 7 && val($pdo, 'SELECT field_id_13 FROM `'.$r['backup_table'].'` WHERE entry_id=8') === '1700000777', 'backup holds every legacy row, stray and orphan included');
// text field 12: stray 'j' (entry 6) and the orphan skipped, '' row of order 3 kept
$r = $clt->convert('channels', 12, Clt_converter::TO_TABLE, TRUE, TRUE);
ok(all($pdo, 'SELECT entry_id FROM exp_channel_data_field_12 ORDER BY entry_id') === array(array('entry_id' => '1'), array('entry_id' => '2'), array('entry_id' => '3'), array('entry_id' => '4')), "text field: stray and orphan skipped, empty '' row of a using entry kept");
// field 30 belongs to products (group 2); orders entries 1 and 3 hold stray values
$r = $clt->convert('channels', 30, Clt_converter::TO_TABLE, TRUE, TRUE);
ok(all($pdo, 'SELECT entry_id FROM exp_channel_data_field_30 ORDER BY entry_id') === array(array('entry_id' => '7')), 'field of products: only the product row copied');

echo "Stray-row tidy (fresh fixture)\n";
shell_exec('mariadb -S '.$sock.' -uroot < '.__DIR__.'/fixture.sql');
$pdo = new PDO("mysql:unix_socket={$sock};dbname=clt_test;charset=utf8", 'root', '');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$clt = new Clt_converter($pdo, 'exp_', 'utf8mb3', 'utf8mb3_unicode_ci');
// a 1.2.x registry (no scope column) with one old backup must keep working
$pdo->exec("CREATE TABLE exp_convert_legacy_tables_backups (backup_id int(10) unsigned NOT NULL AUTO_INCREMENT, created_at datetime NOT NULL, field_group varchar(20) NOT NULL, field_id int(10) unsigned NOT NULL, field_name varchar(100) NOT NULL DEFAULT '', direction varchar(10) NOT NULL, backup_table varchar(64) NOT NULL, field_row mediumtext NULL, column_defs mediumtext NULL, row_count int(10) unsigned NOT NULL DEFAULT 0, PRIMARY KEY (backup_id), KEY backup_table (backup_table))");
$pdo->exec("CREATE TABLE clt_20261201_000000_exp_channel_data_field_99 (entry_id int PRIMARY KEY)");
$pdo->exec("INSERT INTO exp_convert_legacy_tables_backups (created_at, field_group, field_id, field_name, direction, backup_table, column_defs, row_count) VALUES (NOW(),'channels',12,'order_note','to_table','clt_20261201_000000_exp_channel_data_field_99','{}',0)");
$clt->ensureRegistry();
ok(col($pdo, 'exp_convert_legacy_tables_backups', 'scope') !== null, '1.2.x registry gains the scope column');
$list = $clt->backups();
ok(count($list['backups']) === 1 && $list['backups'][0]['direction'] === 'to_table' && $list['backups'][0]['exists'], '1.2.x backup still listed');
// stray rows: field 20 (orders only, bigint DEFAULT 0), field 22 (purchased_items only, text)
$pdo->exec("INSERT INTO exp_channel_data_field_20 (entry_id, field_id_20, field_ft_20) VALUES (5,0,'none'),(6,1701000600,'none'),(7,0,'none')");
$pdo->exec("INSERT INTO exp_channel_data_field_22 (entry_id, field_id_22, field_ft_22) VALUES (1,'','none'),(2,'real text','none')");
$pdo->exec("INSERT INTO exp_channel_data_field_23 (entry_id, field_id_23, field_ft_23) VALUES (1,'fluid field stray','none')");
$pdo->exec("INSERT INTO exp_channel_fields (field_id, field_name, field_label, field_type, legacy_field_data) VALUES (25,'order_lines','Lines','grid','n')");
$pdo->exec("CREATE TABLE exp_channel_data_field_25 (id int unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, entry_id int unsigned NOT NULL, field_id_25 text, field_ft_25 tinytext, KEY entry_id (entry_id))");
$pdo->exec("INSERT INTO exp_channel_data_field_25 (entry_id, field_id_25) VALUES (5,' ')");
$rep = $clt->strayReport();
ok(isset($rep[20]) && $rep[20]['eligible'] && $rep[20]['pairs'][2]['rows'] === 2 && $rep[20]['pairs'][2]['real'] === 1 && $rep[20]['pairs'][3]['rows'] === 1 && $rep[20]['pairs'][3]['real'] === 0, 'report: field 20 stray rows per channel, real vs empty/default');
ok($rep[20]['pairs']['orphans']['rows'] === 1 && $rep[20]['pairs']['orphans']['samples'] === array('1701999999'), 'report: orphan row counted separately with a sample');
ok($rep[22]['pairs'][1]['rows'] === 2 && $rep[22]['pairs'][1]['real'] === 1 && $rep[22]['pairs'][1]['samples'] === array('real text'), "report: text field, '' counts as empty");
ok( ! $rep[23]['eligible'] && (bool) preg_grep('/Fluid/', $rep[23]['reasons']), 'report: field used in Fluid is report only');
ok( ! $rep[25]['eligible'] && (bool) preg_grep('/grid keeps its data/', $rep[25]['reasons']), 'report: Grid field is report only');
ok(isset($rep[30]) && ! $rep[30]['eligible'] && $rep[30]['storage'] === 'legacy' && $rep[30]['pairs'][1]['rows'] === 2, 'report: legacy stray values reported, not tidied');
ok( ! isset($rep[21]) && ! isset($rep[24]), 'fields without stray rows are left out');
$ns = $clt->strayReport(array(20), FALSE, FALSE);
ok($ns[20]['pairs'][2]['samples'] === array() && $ns[20]['pairs']['orphans']['samples'] === array() && $ns[20]['pairs'][2]['real'] === 1, 'no-samples mode: counts kept, no values');
ok($rep[20]['pairs'][2]['site_id'] === 1 && $rep[20]['pairs']['orphans']['site_id'] === null, 'pairs carry site_id (null for orphans)');
$p = $clt->tidyPlan(20, array(1));
ok( ! $p['ok'] && (bool) preg_grep('/uses this field/', $p['errors']), 'tidy refuses a channel that uses the field');
$p = $clt->tidyPlan(20, array(2, 3), FALSE, TRUE);
ok($p['ok'] && $p['rows'] === 2 && $p['real'] === 0, 'empty-only plan picks the two default rows');
ok(throws(function () use ($clt) { $clt->tidy(23); }) !== false && throws(function () use ($clt) { $clt->tidy(30); }) !== false, 'tidy refuses Fluid and legacy fields');
$t1 = $clt->tidy(20, array(2, 3), FALSE, TRUE);
ok($t1['deleted'] === 2 && all($pdo, 'SELECT entry_id FROM exp_channel_data_field_20 ORDER BY entry_id') === array(array('entry_id' => '1'), array('entry_id' => '2'), array('entry_id' => '3'), array('entry_id' => '6'), array('entry_id' => '99')), 'tidy deleted only the empty stray rows');
$b1 = $pdo->query("SELECT * FROM exp_convert_legacy_tables_backups WHERE backup_table = ".$pdo->quote($t1['backup_table']))->fetch(PDO::FETCH_ASSOC);
ok($b1['direction'] === 'tidy' && (int) $b1['row_count'] === 2 && json_decode($b1['scope'], TRUE)['empty_only'] === true, 'tidy backup registered with scope');
$t2 = $clt->tidy(20, NULL, TRUE);
ok($t2['deleted'] === 2 && (int) val($pdo, 'SELECT COUNT(*) FROM exp_channel_data_field_20') === 3, 'tidy of every stray channel plus orphans');
$pdo->exec("INSERT INTO exp_channel_data_field_20 (entry_id, field_id_20) VALUES (5, 42)");
$rp = $clt->restorePlan((int) $b1['backup_id']);
ok($rp['ok'] && $rp['skipped'] === 1 && $rp['changed'] === 0, 'restore plan: entry 5 has a row again, so it is skipped');
$clt->restore((int) $b1['backup_id']);
ok(val($pdo, 'SELECT field_id_20 FROM exp_channel_data_field_20 WHERE entry_id=7') === '0' && val($pdo, 'SELECT field_id_20 FROM exp_channel_data_field_20 WHERE entry_id=5') === '42', 'restore put entry 7 back, left the new entry 5 row alone');
ok((int) val($pdo, 'SELECT COUNT(*) FROM `'.$t1['backup_table'].'`') === 1 && val($pdo, 'SELECT row_count FROM exp_convert_legacy_tables_backups WHERE backup_id='.(int) $b1['backup_id']) === '1', 'skipped row stays in the backup');
$b2 = (int) val($pdo, "SELECT backup_id FROM exp_convert_legacy_tables_backups WHERE backup_table = ".$pdo->quote($t2['backup_table']));
$clt->restore($b2);
ok(val($pdo, 'SELECT field_id_20 FROM exp_channel_data_field_20 WHERE entry_id=6') === '1701000600' && val($pdo, 'SELECT field_id_20 FROM exp_channel_data_field_20 WHERE entry_id=99') === '1701999999', 'restore brought back real and orphan rows');
ok( ! $clt->tableExists($t2['backup_table']) && val($pdo, 'SELECT COUNT(*) FROM exp_convert_legacy_tables_backups WHERE backup_id='.$b2) === '0', 'fully restored backup dropped and unregistered');
ok(val($pdo, 'SELECT COUNT(*) FROM exp_channel_data_field_20') === '7' && val($pdo, 'SELECT COUNT(DISTINCT entry_id) FROM exp_channel_data_field_20') === '7', 'no duplicate rows per entry after restores');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
