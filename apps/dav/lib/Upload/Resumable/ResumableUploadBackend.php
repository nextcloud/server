<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\DAV\Upload\Resumable;

/**
 * How the representation data of a resumable upload is stored until it is complete.
 */
enum ResumableUploadBackend: int {
	/** Appended to a part file next to the target */
	case PartFile = 1;
	/** Uploaded as parts of an object store multipart upload */
	case Multipart = 2;
}
