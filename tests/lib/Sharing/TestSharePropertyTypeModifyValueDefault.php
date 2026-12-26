<?php

/*
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace Test\Sharing;

use NCU\Sharing\Property\ISharePropertyTypeModifyValue;
use NCU\Sharing\Share;

final class TestSharePropertyTypeModifyValueDefault extends TestSharePropertyType1 implements ISharePropertyTypeModifyValue {
	#[\Override]
	public function modifyValueOnSave(?string $oldValue, ?string $newValue): ?string {
		if ($newValue === 'modify-on-save') {
			return 'modified-on-save';
		}

		if ($newValue === 'modify-on-save-old-value') {
			return $oldValue;
		}

		return $newValue;
	}

	#[\Override]
	public function modifyValueOnFormat(?string $value): ?string {
		if ($value === 'modify-on-format') {
			return 'modified-on-format';
		}

		return $value;
	}

	#[\Override]
	public function getDefaultValue(Share $share): string {
		return 'modify-on-save';
	}

	#[\Override]
	public function isRequired(Share $share): bool {
		return true;
	}
}
