<?php
/**
 * Mail settings for the match emails, read from wp-config.php constants.
 *
 * @package TAAS_Core
 */

declare(strict_types=1);
defined( 'ABSPATH' ) || exit;

/**
 * How, and whether, TAAS sends email.
 *
 * Every setting is a constant in wp-config.php, so the server's mail setup
 * stays out of the repository and nothing is sent until someone turns it on:
 *
 *   TAAS_MAIL_MODE            off (default): nothing is queued or sent.
 *                             redirect: every email goes to TAAS_MAIL_REDIRECT_TO instead, for testing.
 *                             live: emails go to their recipients.
 *   TAAS_MAIL_REDIRECT_TO     Test address for redirect mode. Redirect without a valid one is off.
 *   TAAS_MAIL_FROM            Sender address, e.g. taas-noreply@cise.ufl.edu. Unset: WordPress's default.
 *   TAAS_MAIL_FROM_NAME       Sender name, also used to sign the emails. Default: CISE TA Assignments.
 *   TAAS_MAIL_REPLY_TO        Where replies go. Unset: no Reply-To, and the emails do not invite replies.
 *   TAAS_MAIL_RATE_PER_MINUTE Most send attempts per minute, across every web node. Default: 30.
 *   TAAS_SMTP_HOST            Send through this SMTP server instead of PHP's mail(). Unset: mail() and the server's sendmail.
 *   TAAS_SMTP_PORT            Default: 25.
 *   TAAS_SMTP_USER            Sign in to the SMTP server with this user and TAAS_SMTP_PASSWORD. Unset: no sign-in.
 *   TAAS_SMTP_PASSWORD
 *   TAAS_SMTP_SECURE          tls or ssl. Unset: PHPMailer's default, which uses STARTTLS when the server offers it.
 *
 * The TAAS_SMTP_* settings apply to every email WordPress sends, not only TAAS's.
 */
final class TAAS_Mail_Config {

	public const MODE_OFF      = 'off';
	public const MODE_REDIRECT = 'redirect';
	public const MODE_LIVE     = 'live';

	/**
	 * Default send attempts per minute: a cautious guess until IT gives the real limit.
	 */
	private const DEFAULT_RATE = 30;

	/**
	 * Default sender name.
	 */
	private const DEFAULT_FROM_NAME = 'CISE TA Assignments';

	/**
	 * The mail mode in effect.
	 *
	 * @return string One of the MODE_* constants.
	 */
	public static function mode(): string {
		return self::parse_mode(
			defined( 'TAAS_MAIL_MODE' ) ? TAAS_MAIL_MODE : null,
			self::constant_string( 'TAAS_MAIL_REDIRECT_TO' )
		);
	}

	/**
	 * Work out the mail mode from the raw settings: anything unknown, or redirect with no valid address, is off.
	 *
	 * @param mixed       $mode        TAAS_MAIL_MODE, or null if unset.
	 * @param string|null $redirect_to TAAS_MAIL_REDIRECT_TO, or null if unset.
	 * @return string One of the MODE_* constants.
	 */
	public static function parse_mode( mixed $mode, ?string $redirect_to ): string {
		$mode = is_string( $mode ) ? strtolower( trim( $mode ) ) : '';

		if ( self::MODE_LIVE === $mode ) {
			return self::MODE_LIVE;
		}

		if ( self::MODE_REDIRECT === $mode && null !== $redirect_to && self::is_valid_email( $redirect_to ) ) {
			return self::MODE_REDIRECT;
		}

		return self::MODE_OFF;
	}

	/**
	 * Whether emails may be queued and sent at all.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return self::MODE_OFF !== self::mode();
	}

	/**
	 * The test address every email goes to in redirect mode, or null outside it.
	 *
	 * @return string|null
	 */
	public static function redirect_to(): ?string {
		return self::MODE_REDIRECT === self::mode() ? self::constant_string( 'TAAS_MAIL_REDIRECT_TO' ) : null;
	}

	/**
	 * Sender address, or null for WordPress's default.
	 *
	 * @return string|null
	 */
	public static function from_email(): ?string {
		$from = self::constant_string( 'TAAS_MAIL_FROM' );

		return null !== $from && self::is_valid_email( $from ) ? $from : null;
	}

	/**
	 * Sender name, also used to sign the emails.
	 *
	 * @return string
	 */
	public static function from_name(): string {
		return self::constant_string( 'TAAS_MAIL_FROM_NAME' ) ?? self::DEFAULT_FROM_NAME;
	}

	/**
	 * Reply-To address, or null for none.
	 *
	 * @return string|null
	 */
	public static function reply_to(): ?string {
		$reply_to = self::constant_string( 'TAAS_MAIL_REPLY_TO' );

		return null !== $reply_to && self::is_valid_email( $reply_to ) ? $reply_to : null;
	}

	/**
	 * Most send attempts per minute.
	 *
	 * @return int
	 */
	public static function rate_per_minute(): int {
		$rate = defined( 'TAAS_MAIL_RATE_PER_MINUTE' ) ? (int) TAAS_MAIL_RATE_PER_MINUTE : self::DEFAULT_RATE;

		return $rate > 0 ? $rate : self::DEFAULT_RATE;
	}

	/**
	 * Point PHPMailer at TAAS_SMTP_HOST when it is set. Hooked to phpmailer_init.
	 *
	 * @param object $phpmailer The PHPMailer instance wp_mail() is about to use.
	 * @return void
	 */
	public static function configure_phpmailer( $phpmailer ): void {
		$host = self::constant_string( 'TAAS_SMTP_HOST' );

		if ( null === $host ) {
			return;
		}

		$phpmailer->isSMTP();
		// phpcs:disable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer's own property names.
		$phpmailer->Host = $host;
		$phpmailer->Port = defined( 'TAAS_SMTP_PORT' ) ? (int) TAAS_SMTP_PORT : 25;

		$user = self::constant_string( 'TAAS_SMTP_USER' );

		$phpmailer->SMTPAuth = null !== $user;

		if ( null !== $user ) {
			$phpmailer->Username = $user;
			$phpmailer->Password = self::constant_string( 'TAAS_SMTP_PASSWORD' ) ?? '';
		}

		$secure = self::constant_string( 'TAAS_SMTP_SECURE' );

		if ( null !== $secure ) {
			$phpmailer->SMTPSecure = $secure;
		}
		// phpcs:enable WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
	}

	/**
	 * A constant's trimmed string value, or null if it is unset or empty.
	 *
	 * @param string $name Constant name.
	 * @return string|null
	 */
	private static function constant_string( string $name ): ?string {
		if ( ! defined( $name ) ) {
			return null;
		}

		$value = trim( (string) constant( $name ) );

		return '' === $value ? null : $value;
	}

	/**
	 * Whether a string is a usable email address.
	 *
	 * @param string $email Address to check.
	 * @return bool
	 */
	public static function is_valid_email( string $email ): bool {
		return false !== filter_var( $email, FILTER_VALIDATE_EMAIL );
	}
}
