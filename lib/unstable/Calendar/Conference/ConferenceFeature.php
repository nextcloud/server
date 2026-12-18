<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace NCU\Calendar\Conference;

/**
 * Values of the RFC 7986 FEATURE parameter.
 *
 * @experimental 36.0.0
 */
enum ConferenceFeature: string {
	/**
	 * @experimental 36.0.0
	 */
	case AUDIO = 'AUDIO';
	/**
	 * @experimental 36.0.0
	 */
	case CHAT = 'CHAT';
	/**
	 * @experimental 36.0.0
	 */
	case FEED = 'FEED';
	/**
	 * @experimental 36.0.0
	 */
	case MODERATOR = 'MODERATOR';
	/**
	 * @experimental 36.0.0
	 */
	case PHONE = 'PHONE';
	/**
	 * @experimental 36.0.0
	 */
	case SCREEN = 'SCREEN';
	/**
	 * @experimental 36.0.0
	 */
	case VIDEO = 'VIDEO';
}
