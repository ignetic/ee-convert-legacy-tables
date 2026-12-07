<?php $h = function ($s) { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }; ?>
<div class="panel">
<div class="panel-heading"><div class="title-bar"><h3 class="title-bar__title"><?= lang('stray_title') ?></h3></div></div>
<div class="panel-body">

<p><?= lang('stray_desc') ?></p>
<?php if ($picker !== ''): ?><div style="margin-bottom:1em"><?= $picker ?></div><?php endif ?>

<?php if ( ! $report): ?>
	<p><em><?= lang('stray_none') ?></em></p>
<?php else: ?>
<?= form_open($action, array('id' => 'clt-stray')) ?>
<p>
	<button type="button" class="button button--default button--small" onclick="document.querySelectorAll('#clt-stray input[data-empty]:not(:disabled)').forEach(function(c){c.checked=true})"><?= lang('btn_tick_empty') ?></button>
	<button type="button" class="button button--default button--small" onclick="document.querySelectorAll('#clt-stray input[name=&quot;pairs[]&quot;]').forEach(function(c){c.checked=false})"><?= lang('btn_untick') ?></button>
</p>
<div class="table-responsive">
<table cellspacing="0">
	<thead><tr>
		<th></th><th><?= lang('stray_field') ?></th><th><?= lang('stray_channel') ?></th><th><?= lang('rows') ?></th><th><?= lang('stray_real') ?></th><th><?= lang('stray_samples') ?></th><th><?= lang('stray_status') ?></th>
	</tr></thead>
	<tbody>
	<?php foreach ($report as $r): ?>
		<?php foreach ($r['pairs'] as $key => $p): ?>
		<?php $orphan = $key === 'orphans'; $value = $r['id'].':'.($orphan ? 'orphans' : (int) $p['channel_id']); ?>
		<tr>
			<td><input type="checkbox" name="pairs[]" value="<?= $h($value) ?>"<?= $r['eligible'] ? '' : ' disabled' ?><?= ( ! $p['real'] && ! $orphan) ? ' data-empty="1"' : '' ?>></td>
			<td>[<?= (int) $r['id'] ?>] <?= $h($r['label']) ?><br><small><?= $h($r['name'].' - '.$r['type'].', '.$r['storage']) ?></small></td>
			<td><?= $orphan ? '<em>'.lang('stray_orphans').'</em>' : $h($p['channel']) ?></td>
			<td><?= (int) $p['rows'] ?></td>
			<td><?= $p['real'] ? '<strong style="color:#b26b00">'.(int) $p['real'].'</strong>' : '0' ?></td>
			<td><small><?= $h(implode(' | ', $p['samples'])) ?></small></td>
			<td><?php if ($r['eligible']): ?><?= $p['real'] ? '' : lang('stray_empty') ?><?php else: ?><span title="<?= $h(implode(' ', $r['reasons'])) ?>" style="color:#888"><?= lang('stray_report_only') ?>: <?= $h(implode(' ', $r['reasons'])) ?></span><?php endif ?></td>
		</tr>
		<?php endforeach ?>
	<?php endforeach ?>
	</tbody>
</table>
</div>
<p><small><?= lang('stray_real_note') ?></small></p>
<p><label><input type="checkbox" name="empty_only" value="y"> <?= lang('stray_empty_only') ?></label></p>
<p><button type="submit" class="button button--primary" data-work-text="<?= lang('btn_checking') ?>"><?= lang('btn_preview') ?></button></p>
<?= form_close() ?>
<?php endif ?>

</div>
</div>
