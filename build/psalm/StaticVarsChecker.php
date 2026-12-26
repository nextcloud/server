<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Static_;
use Psalm\CodeLocation;
use Psalm\IssueBuffer;
use Psalm\Plugin\EventHandler\AfterClassLikeAnalysisInterface;
use Psalm\Plugin\EventHandler\AfterStatementAnalysisInterface;
use Psalm\Plugin\EventHandler\Event\AfterClassLikeAnalysisEvent;
use Psalm\Plugin\EventHandler\Event\AfterStatementAnalysisEvent;

/**
 * Complains about static property in classes and static vars in methods
 */
class StaticVarsChecker implements AfterStatementAnalysisInterface, AfterClassLikeAnalysisInterface {
	public static function afterStatementAnalysis(AfterStatementAnalysisEvent|AfterClassLikeAnalysisEvent $event): ?bool {
		if ($event instanceof AfterClassLikeAnalysisEvent) {
			return static::afterClassLikeAnalysis($event);
		}
		$stmt = $event->getStmt();
		if ($stmt instanceof Static_) {
			IssueBuffer::maybeAdd(
				// Same logic
				new \Psalm\Issue\ImpureStaticVariable(
					'Static var should not be used as they do not follow requests lifecycle and are hard to reset',
					new CodeLocation($event->getStatementsSource(), $stmt),
				),
				$event->getStatementsSource()->getSuppressedIssues(),
			);
		}
		return null;
	}

	private static function afterClassLikeAnalysis(AfterClassLikeAnalysisEvent $event): ?bool {
		$class_storage = $event->getClasslikeStorage();
		foreach ($class_storage->properties as $name => $property) {
			if (!$property->is_static || !$property->location) {
				continue;
			}
			IssueBuffer::maybeAdd(
				new \Psalm\Issue\ImpureStaticProperty(
					'Static property should not be used as they do not follow requests lifecycle',
					$property->location
				),
				$class_storage->suppressed_issues + $property->suppressed_issues
					+ $event->getStatementsSource()->getSuppressedIssues(),
			);
		}
		return null;
	}
}
