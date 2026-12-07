<?php
/**
 * SPDX-FileCopyrightText: 2021-2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/** @var array $_ */
/** @var \OCP\IL10N $l */
/** @var \OCP\Defaults $theme */

// @codeCoverageIgnoreStart
if (!isset($_)) {
	// Standalone access is not supported; redirect to the root.
	require_once '../../../lib/base.php';

	$urlGenerator = \OCP\Server::get(\OCP\IURLGenerator::class);
	header('Location: ' . $urlGenerator->getAbsoluteURL('/'));
	exit;
}
// @codeCoverageIgnoreEnd

$urlGenerator = \OCP\Server::get(\OCP\IURLGenerator::class);
$backUrl = $urlGenerator->linkTo('', 'index.php');
?>

<?php if (isset($_['content'])): ?>
	<?php print_unescaped($_['content']); ?>
<?php else: ?>
	<div class="body-login-container update">
		<svg class="guest-icon" width="70" height="70" viewBox="0 0 24 24" aria-hidden="true"><path fill="currentColor" d="M8.27,3L3,8.27V15.73L8.27,21H15.73C17.5,19.24 21,15.73 21,15.73V8.27L15.73,3M9.1,5H14.9L19,9.1V14.9L14.9,19H9.1L5,14.9V9.1M11,15H13V17H11V15M11,7H13V13H11V7" /></svg>
		<h2><?php p($l->t('Profile not found')); ?></h2>
		<p class="infogroup"><?php p($l->t('The profile does not exist or is unavailable.')); ?></p>
		<p>
			<a class="button primary" href="<?php p($backUrl); ?>">
				<?php p($l->t('Back to %s', [$theme->getName()])); ?>
			</a>
		</p>
	</div>
<?php endif; ?>
