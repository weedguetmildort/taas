<?php
/**
 * Enum for notifications.status.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * Where one queued email is. Stored as these strings.
 */
enum TAAS_Notification_Status: string {

	/** Waiting to be sent, now or at next_attempt_at. */
	case Queued = 'queued';

	/** Being sent. A row left here by a request that died is marked failed by the next run. */
	case Sending = 'sending';

	/** The mail server accepted it. That is not proof it reached the inbox. */
	case Sent = 'sent';

	/** Sent to the TAAS_MAIL_REDIRECT_TO test address instead of the recipient, so it does not count as sent. */
	case Redirected = 'redirected';

	/** Not sent: a bad address, a rejected recipient, or too many failed attempts. */
	case Failed = 'failed';

	/** Dropped before sending, for example because the term is no longer current. */
	case Cancelled = 'cancelled';

	/**
	 * Whether the email is still on its way, so it must not be queued again.
	 */
	public function is_active(): bool {
		return self::Queued === $this || self::Sending === $this;
	}
}
