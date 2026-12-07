<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('stray_results_title') ?></h3></div></div>
<div class="panel-body">

<?php foreach ($results as $id => $r): ?>
	<?php $f = $r['plan'] ? $r['plan']['field'] : null; ?>
	<h4 style="margin-top:1em; color:<?= $r['ok'] ? '#2a7d2a' : '#c00' ?>">
		<?= $r['ok'] ? '&#10003; '.lang('tidied') : '&#10007; '.lang('failed') ?>:
		[<?= (int) $id ?>] <?= $f ? $h($f['label'].' ('.$f['name'].')') : '' ?>
	</h4>
	<?php if ($r['ok']): ?>
		<p><?= sprintf(lang('tidied_rows'), (int) $r['plan']['deleted']) ?>. <?= lang('backup_kept') ?>: <code><?= $h($r['plan']['backup_table']) ?></code></p>
		<details><summary><?= lang('show_sql_log') ?></summary><pre style="white-space:pre-wrap; font-size:11px"><?= $h(implode("\n", $r['plan']['log'])) ?></pre></details>
	<?php else: ?>
		<pre style="white-space:pre-wrap; font-size:11px"><?= $h($r['message']) ?></pre>
	<?php endif ?>
<?php endforeach ?>

<p style="margin-top:1.5em"><?= lang('caches_cleared') ?> <a href="<?= $cache_url ?>"><?= lang('cache_manager') ?></a>. <?= lang('third_party_caches') ?></p>
<p><?= lang('backups_note') ?> <a href="<?= $backups_url ?>"><?= lang('backups_title') ?></a></p>
<p><a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a></p>

</div>
</div>
