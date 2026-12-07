<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('stray_preview_title') ?></h3></div></div>
<div class="panel-body">

<?php foreach ($plans as $p): ?>
	<?php $f = $p['field']; ?>
	<h4 style="margin-top:1.5em">
		<?= $p['ok'] ? '&#10003;' : '&#10007;' ?>
		[<?= (int) $p['field_id'] ?>] <?= $f ? $h($f['label'].' ('.$f['name'].', '.$f['type'].')') : '' ?>
	</h4>
	<?php if ($p['errors']): ?><ul style="color:#c00"><?php foreach ($p['errors'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['warnings']): ?><ul style="color:#b26b00"><?php foreach ($p['warnings'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['info']): ?><ul><?php foreach ($p['info'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
	<?php if ($p['steps']): ?><ol><?php foreach ($p['steps'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ol><?php endif ?>
<?php endforeach ?>

<?php if ($rows): ?>
	<?php if ($cli): ?><details style="margin-top:1em"><summary>CLI</summary><?php foreach ($cli as $line): ?><p><code><?= $h($line) ?></code></p><?php endforeach ?></details><?php endif ?>
<?= form_open($action) ?>
	<?php foreach ($pairs as $pair): ?><input type="hidden" name="pairs[]" value="<?= $h($pair) ?>"><?php endforeach ?>
	<?php if ($empty_only): ?><input type="hidden" name="empty_only" value="y"><?php endif ?>
	<p style="margin-top:1.5em">
		<button type="submit" class="button button--primary" data-work-text="<?= lang('btn_tidying') ?>"><?= sprintf(lang('btn_tidy_n'), (int) $rows) ?></button>
		<a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a>
	</p>
<?= form_close() ?>
<?php else: ?>
	<p><strong><?= lang('nothing_to_convert') ?></strong> <a href="<?= $back ?>"><?= lang('btn_back') ?></a></p>
<?php endif ?>

</div>
</div>
