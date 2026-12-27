<?php

/**
 * SPDX-FileCopyrightText: 2024 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OC\Files\Search\QueryOptimizer;

use OC\Files\Search\SearchBinaryOperator;
use OC\Files\Search\SearchComparison;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\Files\Search\ISearchBinaryOperator;
use OCP\Files\Search\ISearchComparison;
use OCP\Files\Search\ISearchOperator;

/**
 * Split an IN comparison with more than IQueryBuilder::MAX_IN_PARAMETERS values
 * into multiple IN comparisons joined by OR
 */
class SplitLargeIn extends ReplacingOptimizerStep {
	#[\Override]
	public function processOperator(ISearchOperator &$operator): bool {
		if (
			$operator instanceof ISearchComparison
			&& $operator->getType() === ISearchComparison::COMPARE_IN
			&& count($operator->getValue()) > IQueryBuilder::MAX_IN_PARAMETERS
		) {
			$chunks = array_chunk($operator->getValue(), IQueryBuilder::MAX_IN_PARAMETERS);
			$chunkComparisons = array_map(function (array $values) use ($operator) {
				return new SearchComparison(ISearchComparison::COMPARE_IN, $operator->getField(), $values, $operator->getExtra());
			}, $chunks);

			$operator = new SearchBinaryOperator(ISearchBinaryOperator::OPERATOR_OR, $chunkComparisons);
			return true;
		}
		parent::processOperator($operator);
		return false;
	}
}
