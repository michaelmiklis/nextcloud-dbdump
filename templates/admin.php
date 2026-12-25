<?php

declare(strict_types=1);

// SPDX-License-Identifier: AGPL-3.0-or-later

/** @var \OCP\IL10N $l */
/** @var array $_ */
$methods = [
	'auto' => $l->t('Automatic (native tool, otherwise PHP)'),
	'native' => $l->t('Native tool only (mariadb-dump / mysqldump)'),
	'php' => $l->t('PHP only'),
];
?>
<div id="dbdump" class="section">
	<h2><?php p($l->t('Database dump')); ?></h2>

	<?php if ($_['error'] !== '') { ?>
		<p class="dbdump-note dbdump-note--error"><?php p($_['error']); ?></p>
	<?php } ?>
	<?php if ($_['cronMode'] !== 'cron') { ?>
		<p class="dbdump-note"><?php p($l->t('Background jobs are not executed by the system cron. Dumps may be delayed or aborted, the mode "Cron" is recommended.')); ?></p>
	<?php } ?>

	<form id="dbdump-form">
		<label for="dbdump-directory"><?php p($l->t('Directory')); ?></label>
		<input type="text" id="dbdump-directory" value="<?php p($_['directory']); ?>" placeholder="<?php p($_['defaultDirectory']); ?>">

		<label for="dbdump-retention"><?php p($l->t('Number of dumps to keep')); ?></label>
		<input type="number" id="dbdump-retention" min="1" required value="<?php p((string)$_['retention']); ?>">

		<label for="dbdump-interval"><?php p($l->t('Interval in hours')); ?></label>
		<input type="number" id="dbdump-interval" min="1" required value="<?php p((string)$_['intervalHours']); ?>">

		<label for="dbdump-method"<?php if (!$_['isMysql']) { ?> hidden<?php } ?>><?php p($l->t('Method')); ?></label>
		<select id="dbdump-method"<?php if (!$_['isMysql']) { ?> hidden<?php } ?>>
			<?php foreach ($methods as $value => $label) { ?>
				<option value="<?php p($value); ?>"<?php if ($value === $_['method']) { ?> selected<?php } ?>><?php p($label); ?></option>
			<?php } ?>
		</select>

		<div class="dbdump-actions">
			<button type="submit" class="primary"><?php p($l->t('Save')); ?></button>
			<button type="button" id="dbdump-run"><?php p($l->t('Create dump now')); ?></button>
			<span id="dbdump-message" role="status"></span>
		</div>
	</form>

	<h3><?php p($l->t('Last run')); ?></h3>
	<?php if ($_['lastRun'] === []) { ?>
		<p><?php p($l->t('No dump has been created yet.')); ?></p>
	<?php } elseif ($_['lastRun']['success']) { ?>
		<p><?php p($l->t('%1$s: successful (%2$s, %3$s s, method %4$s)', [$_['lastRun']['time'], $_['lastRun']['size'], (string)$_['lastRun']['duration'], $_['lastRun']['method']])); ?></p>
	<?php } else { ?>
		<p class="dbdump-note dbdump-note--error"><?php p($l->t('%1$s: failed: %2$s', [$_['lastRun']['time'], $_['lastRun']['error']])); ?></p>
	<?php } ?>

	<?php if ($_['dumps'] !== []) { ?>
		<h3><?php p($l->t('Existing dumps')); ?></h3>
		<table>
			<thead>
				<tr><th><?php p($l->t('File')); ?></th><th><?php p($l->t('Created')); ?></th><th><?php p($l->t('Size')); ?></th></tr>
			</thead>
			<tbody>
				<?php foreach ($_['dumps'] as $dump) { ?>
					<tr><td><?php p($dump['name']); ?></td><td><?php p($dump['time']); ?></td><td><?php p($dump['size']); ?></td></tr>
				<?php } ?>
			</tbody>
		</table>
	<?php } ?>

	<?php if ($_['logCommand'] !== '') { ?>
		<h3><?php p($l->t('Logging')); ?></h3>
		<p><?php p($l->t('With the current log level, only warnings and errors are logged. To log successful dumps as well, run this command:')); ?></p>
		<p><code><?php p($_['logCommand']); ?></code></p>
	<?php } ?>
</div>
