<?php
/**
 * Malware scanning for chat attachments, behind one adapter interface.
 *
 * @package ZinnDigital\ZinnChat
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnChat\Attachments;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A file scanner. Each implementation answers for one file on disk, before any byte of it is
 * delivered to anybody.
 *
 * ⛔ `scan()` returns `error` when it could not look; an error is never `clean` (the caller holds
 * or refuses the file). A host can plug its own antivirus in with the `zinn_chat_file_scanners`
 * filter (an array of Scanner objects, run in order, the first `infected` wins).
 */
interface Scanner {

	/**
	 * Short machine name shown to the site owner ("clamav", "builtin").
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * Is this scanner usable on this server right now?
	 *
	 * @return bool
	 */
	public function available(): bool;

	/**
	 * Scan one file.
	 *
	 * @param string $path Absolute path of the stored file.
	 * @param string $mime The type sniffed from its first bytes.
	 * @return array{verdict: string, signature: string} `clean`, `infected` or `error`.
	 */
	public function scan( string $path, string $mime ): array;
}
