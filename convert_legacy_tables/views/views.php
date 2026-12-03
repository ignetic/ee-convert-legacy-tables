<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('views_title') ?></h3></div></div>
<div class="panel-body">

<p><?= lang('views_desc') ?></p>

<?php if ($views): ?>
<div class="table-responsive">
<table cellspacing="0">
	<thead><tr><th><?= lang('view') ?></th><th><?= lang('channels') ?></th><th><?= lang('updated') ?></th><th></th></tr></thead>
	<tbody>
	<?php foreach ($views as $v): ?>
	<tr>
		<td><code><?= $h($v['view_name']) ?></code></td>
		<td><?= $h($v['channel_names']) ?></td>
		<td><?= $h($v['updated_at']) ?></td>
		<td>
			<?= form_open($action, array('style' => 'display:inline', 'onsubmit' => "return confirm('".lang('confirm_drop_view')."')")) ?>
				<input type="hidden" name="action" value="drop">
				<input type="hidden" name="view_name" value="<?= $h($v['view_name']) ?>">
				<button type="submit" class="button button--danger button--small"><?= lang('btn_drop') ?></button>
			<?= form_close() ?>
		</td>
	</tr>
	<?php endforeach ?>
	</tbody>
</table>
</div>
<?= form_open($action) ?>
	<input type="hidden" name="action" value="refresh">
	<p><button type="submit" class="button button--default"><?= lang('btn_refresh_views') ?></button></p>
<?= form_close() ?>
<?php endif ?>

<h4 style="margin-top:1.5em"><?= lang('create_view') ?></h4>
<?= form_open($action) ?>
	<input type="hidden" name="action" value="create">
	<p><?= lang('channels') ?>:</p>
	<div style="max-height:220px; overflow:auto; border:1px solid #ddd; padding:6px">
	<?php foreach ($channels as $c): ?>
		<label style="display:block"><input type="checkbox" name="channels[]" value="<?= $h($c['channel_name']) ?>"> <?= $h($c['channel_title']) ?> <small>(<?= $h($c['channel_name']) ?>)</small></label>
	<?php endforeach ?>
	</div>
	<p><?= lang('view_name') ?>: <input type="text" name="view_name" placeholder="v_orders" style="width:240px" maxlength="64"></p>
	<p><button type="submit" class="button button--primary"><?= lang('btn_create_view') ?></button></p>
<?= form_close() ?>

</div>
</div>
