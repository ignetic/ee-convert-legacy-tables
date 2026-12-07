<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('preview_title') ?></h3></div></div>
<div class="panel-body">

<p><?= lang('preview_desc') ?></p>

<p>
	<?= lang('data_table') ?>: ~<?= $h($stats['rows_estimate']) ?> rows, <?= $h($stats['size_mb']) ?> MB, <?= $h($stats['engine']) ?> <?= $h($stats['row_format']) ?>.
	<?= sprintf(lang('rebuilds_note'), (int) $rebuilds) ?>
</p>

<?php if ($rebuilds >= 2 || strcasecmp((string) $stats['row_format'], 'Compressed') === 0): ?>
<div class="app-notice app-notice--inline app-notice---attention"><div class="app-notice__content">
	<p><?= lang('timeout_warning') ?></p>
	<?php foreach ($cli as $line): ?><p><code><?= $h($line) ?></code></p><?php endforeach ?>
</div></div>
<?php endif ?>

<?php foreach ($plans as $p): ?>
	<?php $f = $p['field']; ?>
	<h4 style="margin-top:1.5em">
		<?= $p['ok'] ? '&#10003;' : '&#10007;' ?>
		[<?= (int) $p['field_id'] ?>] <?= $f ? $h($f['label'].' ('.$f['name'].', '.$f['type'].')') : '' ?>
		&rarr; <?= $p['direction'] === 'to_table' ? lang('own_table') : lang('legacy_storage') ?>
	</h4>
	<?php if ($p['errors']): ?><ul style="color:#c00"><?php foreach ($p['errors'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['warnings']): ?><ul style="color:#b26b00"><?php foreach ($p['warnings'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['info']): ?><ul><?php foreach ($p['info'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['steps']): ?><ol><?php foreach ($p['steps'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ol><?php endif ?>
<?php endforeach ?>

<?php if ($ok_count): ?>
<?= form_open($action) ?>
	<?php foreach ($plans as $p): if ( ! $p['ok']) continue; ?>
		<input type="hidden" name="<?= $p['direction'] === 'to_table' ? 'to_table' : 'to_legacy' ?>[]" value="<?= (int) $p['field_id'] ?>">
	<?php endforeach ?>
	<p style="margin-top:1.5em">
	<?php if ( ! empty($skip_stray)): ?>
		<input type="hidden" name="skip_stray" value="y">
		<input type="hidden" name="backup" value="y">
		<label><input type="checkbox" checked disabled> <?= lang('keep_backup') ?></label> <small>(<?= lang('backup_required_skip_stray') ?>)</small><br>
	<?php else: ?>
		<label><input type="checkbox" name="backup" value="y" checked> <?= lang('keep_backup') ?></label><br>
	<?php endif ?>
		<small><?= lang('keep_backup_desc') ?></small>
	</p>
	<p>
		<button type="submit" class="button button--primary" data-work-text="<?= lang('btn_converting') ?>"><?= sprintf(lang('btn_convert_n'), (int) $ok_count) ?></button>
		<a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a>
	</p>
<?= form_close() ?>
<?php else: ?>
	<p><strong><?= lang('nothing_to_convert') ?></strong> <a href="<?= $back ?>"><?= lang('btn_back') ?></a></p>
<?php endif ?>

</div>
</div>
