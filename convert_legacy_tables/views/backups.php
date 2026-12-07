<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('backups_title') ?></h3></div></div>
<div class="panel-body">

<p><?= lang('backups_desc') ?></p>

<?php if ( ! $backups && ! $unregistered): ?>
	<p><em><?= lang('no_backups') ?></em></p>
<?php endif ?>

<?php if ($backups): ?>
<div class="table-responsive">
<table cellspacing="0">
	<thead><tr>
		<th>ID</th><th><?= lang('created') ?></th><th><?= lang('field') ?></th><th><?= lang('direction') ?></th><th><?= lang('rows') ?></th><th><?= lang('table') ?></th><th></th>
	</tr></thead>
	<tbody>
	<?php foreach ($backups as $b): ?>
	<tr>
		<td><?= (int) $b['backup_id'] ?></td>
		<td><?= $h($b['created_at']) ?></td>
		<td><?= $h($b['field_group'].' #'.$b['field_id'].' '.$b['field_name']) ?></td>
		<td><?= $b['direction'] === 'to_table' ? lang('moved_to_table') : ($b['direction'] === 'tidy' ? lang('tidied_stray') : lang('moved_to_legacy')) ?></td>
		<td><?= (int) $b['row_count'] ?></td>
		<td><code><?= $h($b['backup_table']) ?></code><?= $b['exists'] ? '' : ' <span style="color:#c00">('.lang('missing').')</span>' ?></td>
		<td style="white-space:nowrap">
			<?php if ($b['exists']): ?><a class="button button--default button--small" href="<?= $restore_url.'/'.(int) $b['backup_id'] ?>"><?= lang('btn_restore') ?></a><?php endif ?>
			<?= form_open($drop_url, array('style' => 'display:inline', 'onsubmit' => "return confirm('".lang('confirm_drop_backup')."')")) ?>
				<input type="hidden" name="backup_id" value="<?= (int) $b['backup_id'] ?>">
				<button type="submit" class="button button--danger button--small"><?= lang('btn_drop') ?></button>
			<?= form_close() ?>
		</td>
	</tr>
	<?php endforeach ?>
	</tbody>
</table>
</div>
<?php endif ?>

<?php if ($unregistered): ?>
	<h4 style="margin-top:1.5em"><?= lang('unregistered_backups') ?></h4>
	<p><?= lang('unregistered_backups_desc') ?></p>
	<ul>
	<?php foreach ($unregistered as $t): ?>
		<li><code><?= $h($t) ?></code>
			<?= form_open($drop_url, array('style' => 'display:inline', 'onsubmit' => "return confirm('".lang('confirm_drop_backup')."')")) ?>
				<input type="hidden" name="table" value="<?= $h($t) ?>">
				<button type="submit" class="button button--danger button--small"><?= lang('btn_drop') ?></button>
			<?= form_close() ?>
		</li>
	<?php endforeach ?>
	</ul>
<?php endif ?>

</div>
</div>
