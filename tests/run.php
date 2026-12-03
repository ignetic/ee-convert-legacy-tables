<?php
// Tests for Convert Legacy Tables against a THROWAWAY MariaDB/MySQL server.
// It drops and recreates a database named clt_test on that server, so never point it at a real one.
//
//   mkdir -p /tmp/clt-test/data && mariadb-install-db --no-defaults --datadir=/tmp/clt-test/data --auth-root-authentication-method=normal
//   mariadbd --no-defaults --datadir=/tmp/clt-test/data --socket=/tmp/clt-test/m.sock --skip-networking &
//   CLT_TEST_SOCKET=/tmp/clt-test/m.sock php tests/run.php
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

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
