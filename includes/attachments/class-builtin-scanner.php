<?php
/**
 * Built-in content checks: always run, with or without an antivirus engine.
 *
 * @package ZinnDigital\ZinnChat
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnChat\Attachments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Refuses what should never travel through a support chat: executables, server scripts hidden
 * inside an image or a document, PDFs that run code, Office files with macros, and the EICAR
 * test file (so an owner can prove the scan works). Not a replacement for an antivirus engine:
 * the settings page says which scanners checked each file.
 */
final class Builtin_Scanner implements Scanner {

	/** The EICAR test string, kept in two halves so this file is not itself flagged. */
	private const EICAR_HEAD = 'X5O!P%@AP[4\\PZX54(P^)7CC)7}$EICAR';

	/** Second half of the EICAR test string. */
	private const EICAR_TAIL = '-STANDARD-ANTIVIRUS-TEST-FILE!$H+H*';

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return 'builtin';
	}

	/**
	 * {@inheritDoc}
	 */
	public function available(): bool {
		return true;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param string $path Absolute path.
	 * @param string $mime Sniffed type.
	 * @return array{verdict: string, signature: string}
	 */
	public function scan( string $path, string $mime ): array {
		if ( ! is_file( $path ) || ! is_readable( $path ) ) {
			return array(
				'verdict'   => 'error',
				'signature' => 'unreadable',
			);
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file the plugin just stored.
		$data = file_get_contents( $path );
		if ( false === $data ) {
			return array(
				'verdict'   => 'error',
				'signature' => 'unreadable',
			);
		}
		$hit = self::signature( $data, $mime );
		return array(
			'verdict'   => '' === $hit ? 'clean' : 'infected',
			'signature' => $hit,
		);
	}

	/**
	 * The first rule a file breaks, or '' when it breaks none.
	 *
	 * @param string $data File bytes.
	 * @param string $mime Sniffed type.
	 * @return string
	 */
	public static function signature( string $data, string $mime ): string {
		if ( false !== strpos( $data, self::EICAR_HEAD . self::EICAR_TAIL ) ) {
			return 'EICAR-Test-File';
		}
		$head = substr( $data, 0, 4 );
		if ( 'MZ' === substr( $head, 0, 2 ) || "\x7fELF" === $head || "\xcf\xfa\xed\xfe" === $head || '#!' === substr( $head, 0, 2 ) ) {
			return 'Executable';
		}
		if ( preg_match( '/<\?(php|=)/i', $data ) ) {
			return 'Embedded-Server-Script';
		}
		$text = 0 === strpos( $mime, 'text/' );
		if ( ! $text && preg_match( '/<script[\s>]|<html[\s>]|<svg[\s>]/i', substr( $data, 0, 4096 ) ) ) {
			return 'Embedded-Html';
		}
		if ( 'application/pdf' === $mime && preg_match( '#/(JavaScript|JS|Launch|EmbeddedFile|RichMedia|XFA)\b#', $data ) ) {
			return 'Pdf-Active-Content';
		}
		if ( 'PK' === substr( $head, 0, 2 ) && preg_match( '/vbaProject\.bin|\.(exe|dll|js|vbs|bat|cmd|ps1|scr|jar)\b/i', $data ) ) {
			return 'Archive-Executable-Or-Macro';
		}
		return '';
	}
}
