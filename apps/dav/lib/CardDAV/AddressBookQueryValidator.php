<?php

declare(strict_types=1);

// This file is part of the sabre/dav package.
//
// SPDX-FileCopyrightText: fruux GmbH (https://fruux.com/)
// SPDX-License-Identifier: BSD-3-Clause

namespace OCA\DAV\CardDAV;

use Sabre\DAV\StringUtil;
use Sabre\VObject\Reader;

/**
 * Checks if a vCard matches the filters of an addressbook-query
 */
class AddressBookQueryValidator {
	/**
	 * Validates if a vCard makes it through a list of filters
	 *
	 * @param array $filters prop-filters as parsed by \Sabre\CardDAV\Xml\Request\AddressBookQueryReport
	 * @param string $test anyof or allof (which means OR or AND)
	 */
	public function validate(string $vcardData, array $filters, string $test): bool {
		if (!$filters) {
			return true;
		}
		$vcard = Reader::read($vcardData);

		foreach ($filters as $filter) {
			$isDefined = isset($vcard->{$filter['name']});
			if ($filter['is-not-defined']) {
				$success = !$isDefined;
			} elseif ((!$filter['param-filters'] && !$filter['text-matches']) || !$isDefined) {
				// We only need to check for existence
				$success = $isDefined;
			} else {
				$vProperties = $vcard->select($filter['name']);

				$results = [];
				if ($filter['param-filters']) {
					$results[] = $this->validateParamFilters($vProperties, $filter['param-filters'], $filter['test']);
				}
				if ($filter['text-matches']) {
					$texts = [];
					foreach ($vProperties as $vProperty) {
						$texts[] = $vProperty->getValue();
					}

					$results[] = $this->validateTextMatches($texts, $filter['text-matches'], $filter['test']);
				}

				if (count($results) === 1) {
					$success = $results[0];
				} elseif ($filter['test'] === 'anyof') {
					$success = $results[0] || $results[1];
				} else {
					$success = $results[0] && $results[1];
				}
			}

			// There are two conditions where we can already determine whether
			// or not this filter succeeds.
			if ($test === 'anyof' && $success) {
				// Destroy circular references so PHP will GC the object.
				$vcard->destroy();

				return true;
			}
			if ($test === 'allof' && !$success) {
				// Destroy circular references so PHP will GC the object.
				$vcard->destroy();

				return false;
			}
		}

		// Destroy circular references so PHP will GC the object.
		$vcard->destroy();

		// If we got all the way here, it means we haven't been able to
		// determine early if the test failed or not.
		//
		// This implies for 'anyof' that the test failed, and for 'allof' that
		// we succeeded. Sounds weird, but makes sense.
		return $test === 'allof';
	}

	/**
	 * Validates if a param-filter can be applied to a specific property
	 *
	 * Only the first parameter of the passed property is validated, any
	 * subsequent parameters with the same name are ignored.
	 *
	 * @param string $test anyof or allof (which means OR or AND)
	 */
	public function validateParamFilters(array $vProperties, array $filters, string $test): bool {
		foreach ($filters as $filter) {
			$isDefined = false;
			foreach ($vProperties as $vProperty) {
				$isDefined = isset($vProperty[$filter['name']]);
				if ($isDefined) {
					break;
				}
			}

			if ($filter['is-not-defined']) {
				$success = !$isDefined;
			} elseif (!$filter['text-match'] || !$isDefined) {
				// If there's no text-match, we can just check for existence
				$success = $isDefined;
			} else {
				$success = false;
				foreach ($vProperties as $vProperty) {
					// If we got all the way here, we'll need to validate the
					// text-match filter.
					if (isset($vProperty[$filter['name']])) {
						$success = StringUtil::textMatch(
							$vProperty[$filter['name']]->getValue(),
							$filter['text-match']['value'],
							$filter['text-match']['collation'],
							$filter['text-match']['match-type']
						);
						if ($filter['text-match']['negate-condition']) {
							$success = !$success;
						}
					}
					if ($success) {
						break;
					}
				}
			}

			// There are two conditions where we can already determine whether
			// or not this filter succeeds.
			if ($test === 'anyof' && $success) {
				return true;
			}
			if ($test === 'allof' && !$success) {
				return false;
			}
		}

		// If we got all the way here, it means we haven't been able to
		// determine early if the test failed or not.
		//
		// This implies for 'anyof' that the test failed, and for 'allof' that
		// we succeeded. Sounds weird, but makes sense.
		return $test === 'allof';
	}

	/**
	 * Validates if a text-filter can be applied to a specific property
	 *
	 * @param string $test anyof or allof (which means OR or AND)
	 */
	public function validateTextMatches(array $texts, array $filters, string $test): bool {
		foreach ($filters as $filter) {
			$success = false;
			foreach ($texts as $haystack) {
				$success = StringUtil::textMatch($haystack, $filter['value'], $filter['collation'], $filter['match-type']);
				if ($filter['negate-condition']) {
					$success = !$success;
				}

				// Breaking on the first match
				if ($success) {
					break;
				}
			}

			if ($success && $test === 'anyof') {
				return true;
			}

			if (!$success && $test === 'allof') {
				return false;
			}
		}

		// If we got all the way here, it means we haven't been able to
		// determine early if the test failed or not.
		//
		// This implies for 'anyof' that the test failed, and for 'allof' that
		// we succeeded. Sounds weird, but makes sense.
		return $test === 'allof';
	}
}
