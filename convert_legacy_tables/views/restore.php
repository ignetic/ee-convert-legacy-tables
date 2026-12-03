<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('restore_title') ?></h3></div></div>
<div class="panel-body">

<?php $b = $plan['backup']; ?>
<?php if ($b): ?>
	<p><code><?= $h($b['backup_table']) ?></code> &mdash; <?= $h($b['field_group'].' #'.$b['field_id'].' '.$b['field_name']) ?>, <?= $h($b['created_at']) ?></p>
<?php endif ?>

<?php if ($plan['errors']): ?><ul style="color:#c00"><?php foreach ($plan['errors'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($plan['warnings']): ?><ul style="color:#b26b00"><?php foreach ($plan['warnings'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ul><?php endif ?>
<?php if ($plan['steps']): ?><ol><?php foreach ($plan['steps'] as $m): ?><li><?= $h($m) ?></li><?php endforeach ?></ol><?php endif ?>

<?php if ($plan['ok']): ?>
<?= form_open($action) ?>
	<?php if ($plan['changed']): ?>
		<p><label><input type="checkbox" name="force" value="y"> <?= sprintf(lang('restore_force'), (int) $plan['changed']) ?></label></p>
	<?php endif ?>
	<p>
		<button type="submit" class="button button--primary"><?= lang('btn_restore') ?></button>
		<a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a>
	</p>
<?= form_close() ?>
<?php else: ?>
	<p><a class="button button--default" href="<?= $back ?>"><?= lang('btn_back') ?></a></p>
<?php endif ?>

</div>
</div>
