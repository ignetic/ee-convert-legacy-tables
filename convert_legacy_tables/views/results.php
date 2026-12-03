<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('results_title') ?></h3></div></div>
<div class="panel-body">

<?php foreach ($results as $id => $r): ?>
	<?php $f = $r['plan'] ? $r['plan']['field'] : null; ?>
	<h4 style="margin-top:1em; color:<?= $r['ok'] ? '#2a7d2a' : '#c00' ?>">
		<?= $r['ok'] ? '&#10003; '.lang('converted') : '&#10007; '.lang('failed') ?>:
		[<?= (int) $id ?>] <?= $f ? $h($f['label'].' ('.$f['name'].')') : '' ?>
	</h4>
	<?php if ($r['ok']): ?>
		<?php if ( ! empty($r['plan']['backup_table'])): ?><p><?= lang('backup_kept') ?>: <code><?= $h($r['plan']['backup_table']) ?></code></p><?php endif ?>
		<details><summary><?= lang('show_sql_log') ?></summary><pre style="white-space:pre-wrap; font-size:11px"><?= $h(implode("\n", $r['plan']['log'])) ?></pre></details>
	<?php else: ?>
		<pre style="white-space:pre-wrap; font-size:11px"><?= $h($r['message']) ?></pre>
	<?php endif ?>
<?php endforeach ?>

<?php if ($views): ?>
	<h4 style="margin-top:1.5em"><?= lang('views_title') ?></h4>
	<ul>
	<?php foreach ($views as $name => $err): ?>
		<li><?= $h($name) ?>: <?= $err ? '<span style="color:#c00">'.$h($err).'</span>' : lang('view_rebuilt') ?></li>
	<?php endforeach ?>
	</ul>
<?php endif ?>

<p style="margin-top:1.5em"><?= lang('caches_cleared') ?> <a href="<?= $cache_url ?>"><?= lang('cache_manager') ?></a>. <?= lang('third_party_caches') ?></p>
<?php if ($backup): ?><p><?= lang('backups_note') ?> <a href="<?= $backups_url ?>"><?= lang('backups_title') ?></a></p><?php endif ?>
<p><a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a></p>

</div>
</div>
