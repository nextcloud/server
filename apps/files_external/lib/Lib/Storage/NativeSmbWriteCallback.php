<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Lib\Storage;

use Icewind\Streams\CallbackWrapper;

final class NativeSmbWriteCallback extends CallbackWrapper {
	#[\Override]
	public function stream_flush(): bool {
		// NativeWriteStream does not implement flush. Delivery is checked
		// after the native stream has closed and sent its buffered data.
		return true;
	}
}
