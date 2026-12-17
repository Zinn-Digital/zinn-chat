<?php
/**
 * Chat files in local mode: the visitor's file is checked here, then kept on our service.
 *
 * @package ZinnDigital\ZinnChat
 */

declare( strict_types = 1 );

namespace ZinnDigital\ZinnChat\Attachments;

use ZinnDigital\ZinnChat\Conversations;
use ZinnDigital\ZinnChat\Settings;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local mode keeps the conversation in WordPress, but a file never lives in the uploads folder:
 * a chat file is untrusted bytes from an anonymous visitor, and serving it from the site's own
 * domain would make the site a host for whatever was sent. Instead:
 *
 * 1. the file is checked here first (every Scanner, the built-in one always), and refused at
 *    once when one of them finds something;
 * 2. a clean file goes to the Zinn Digital chat service for this site's chat key (an engine
 *    conversation is opened lazily for the WordPress conversation, its id and visitor token
 *    kept server-side on that row, never sent to the browser), which scans it again, stores it
 *    and serves it from its own domain with `nosniff` and a sandbox CSP;
 * 3. the WordPress message keeps the file's id, name, type, size and state (`files` column);
 *    the link is fetched fresh (24 h signed) every time someone opens it, via a redirect route.
 *
 * ⛔ No chat key → no files (the widget hides the paperclip; Settings says why). The readme
 * discloses that files go to our service.
 */
final class Relay {

	/** Largest file accepted, the same ceiling the service applies. */
	public const MAX_BYTES = 10485760;

	/** Types a visitor may send; checked against the sniffed type, never the file name. */
	public const TYPES = array( 'image/png', 'image/jpeg', 'image/gif', 'image/webp', 'application/pdf', 'text/plain' );

	/**
	 * Files on for this site? Only with a chat key, which is where they are kept.
	 *
	 * @return bool
	 */
	public static function enabled(): bool {
		return '' !== self::key();
	}

	/**
	 * The site's chat key, or ''.
	 *
	 * @return string
	 */
	private static function key(): string {
		$all = Settings::all();
		return trim( (string) ( $all['public_key'] ?? '' ) );
	}

	/**
	 * The service base URL.
	 *
	 * @return string
	 */
	private static function base(): string {
		$all = Settings::all();
		return untrailingslashit( (string) ( $all['api_base'] ?? 'https://api.zinndigital.com' ) );
	}

	/**
	 * Every scanner that can run here: the built-in one always, then any a host plugs in.
	 *
	 * @return array<int, Scanner>
	 */
	public static function scanners(): array {
		$list = array( new Builtin_Scanner() );
		/**
		 * Filters the scanners a chat file passes before it leaves this site.
		 *
		 * @param array<int, Scanner> $list Scanners, run in order; the first `infected` wins.
		 */
		$list = apply_filters( 'zinn_chat_file_scanners', $list );
		return array_values(
			array_filter(
				is_array( $list ) ? $list : array(),
				static function ( $s ): bool {
					return $s instanceof Scanner && $s->available();
				}
			)
		);
	}

	/**
	 * Check one uploaded file here. `ok` true, or the refusal code the widget shows words for.
	 *
	 * @param string $path Temporary path.
	 * @param string $name Original name.
	 * @return array{ok: bool, code: string, mime: string}
	 */
	public static function precheck( string $path, string $name ): array {
		$size = is_file( $path ) ? (int) filesize( $path ) : 0;
		if ( $size <= 0 ) {
			return array(
				'ok'   => false,
				'code' => 'empty',
				'mime' => '',
			);
		}
		if ( $size > self::MAX_BYTES ) {
			return array(
				'ok'   => false,
				'code' => 'too_big',
				'mime' => '',
			);
		}
		$check = wp_check_filetype_and_ext( $path, $name );
		$mime  = (string) ( $check['type'] ?? '' );
		if ( '' === $mime && function_exists( 'mime_content_type' ) ) {
			$mime = (string) mime_content_type( $path );
		}
		if ( ! in_array( $mime, self::TYPES, true ) ) {
			return array(
				'ok'   => false,
				'code' => 'type',
				'mime' => $mime,
			);
		}
		foreach ( self::scanners() as $scanner ) {
			$verdict = $scanner->scan( $path, $mime );
			if ( 'infected' === ( $verdict['verdict'] ?? '' ) ) {
				return array(
					'ok'   => false,
					'code' => 'unsafe',
					'mime' => $mime,
				);
			}
		}
		return array(
			'ok'   => true,
			'code' => '',
			'mime' => $mime,
		);
	}

	/**
	 * The service conversation behind a WordPress conversation, opened on first use.
	 *
	 * @param array<string, mixed> $conversation WordPress conversation row.
	 * @return array{id: string, token: string}|null
	 */
	public static function engine_conversation( array $conversation ): ?array {
		$id    = (string) ( $conversation['engine_conversation'] ?? '' );
		$token = (string) ( $conversation['engine_token'] ?? '' );
		if ( '' !== $id && '' !== $token ) {
			return array(
				'id'    => $id,
				'token' => $token,
			);
		}
		$response = wp_remote_post(
			self::base() . '/v1/public/chat/' . rawurlencode( self::key() ) . '/conversations',
			array(
				'timeout' => 15,
				'headers' => array(
					'Content-Type' => 'application/json',
					'Origin'       => untrailingslashit( home_url() ),
				),
				'body'    => (string) wp_json_encode(
					array(
						/* translators: %d: the WordPress chat conversation number. */
						'message'  => sprintf( __( 'Files sent in the WordPress chat, conversation #%d.', 'zinn-chat' ), (int) $conversation['id'] ),
						'page_url' => (string) ( $conversation['page_url'] ?? home_url( '/' ) ),
						'locale'   => substr( (string) ( $conversation['language'] ?? 'en' ), 0, 10 ),
						// A note for staff, never a question: the assistant does not answer it.
						'relay'    => true,
					)
				),
			)
		);
		if ( is_wp_error( $response ) || 201 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return null;
		}
		$json  = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		$id    = is_array( $json ) ? (string) ( $json['conversation_id'] ?? '' ) : '';
		$token = is_array( $json ) ? (string) ( $json['visitor_token'] ?? '' ) : '';
		if ( '' === $id || '' === $token ) {
			return null;
		}
		Conversations::update(
			(int) $conversation['id'],
			array(
				'engine_conversation' => $id,
				'engine_token'        => $token,
			)
		);
		return array(
			'id'    => $id,
			'token' => $token,
		);
	}

	/**
	 * Send one checked file to the service. The file record, or the refusal code.
	 *
	 * @param array<string, mixed> $conversation WordPress conversation row.
	 * @param string               $path         Temporary path.
	 * @param string               $name         Original name.
	 * @param string               $mime         Sniffed type.
	 * @return array{ok: bool, code: string, file: array<string, mixed>}
	 */
	public static function send( array $conversation, string $path, string $name, string $mime ): array {
		$engine = self::engine_conversation( $conversation );
		if ( null === $engine ) {
			return array(
				'ok'   => false,
				'code' => 'unavailable',
				'file' => array(),
			);
		}
		$boundary = 'zc' . wp_generate_password( 24, false );
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- the upload PHP just stored.
		$bytes    = (string) file_get_contents( $path );
		$safe     = sanitize_file_name( $name );
		$body     = '--' . $boundary . "\r\n"
			. 'Content-Disposition: form-data; name="file"; filename="' . $safe . "\"\r\n"
			. 'Content-Type: ' . $mime . "\r\n\r\n"
			. $bytes . "\r\n--" . $boundary . "--\r\n";
		$response = wp_remote_post(
			self::base() . '/v1/public/chat/' . rawurlencode( self::key() ) . '/conversations/' . rawurlencode( $engine['id'] ) . '/attachments',
			array(
				'timeout' => 60,
				'headers' => array(
					'Content-Type'      => 'multipart/form-data; boundary=' . $boundary,
					'Origin'            => untrailingslashit( home_url() ),
					'X-Zinn-Chat-Token' => $engine['token'],
				),
				'body'    => $body,
			)
		);
		if ( is_wp_error( $response ) ) {
			return array(
				'ok'   => false,
				'code' => 'unavailable',
				'file' => array(),
			);
		}
		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( 422 === $status ) {
			return array(
				'ok'   => false,
				'code' => 'unsafe',
				'file' => array(),
			);
		}
		if ( 429 === $status ) {
			return array(
				'ok'   => false,
				'code' => 'busy',
				'file' => array(),
			);
		}
		if ( 201 !== $status ) {
			return array(
				'ok'   => false,
				'code' => 'unavailable',
				'file' => array(),
			);
		}
		$file = self::newest_file( json_decode( (string) wp_remote_retrieve_body( $response ), true ), $safe );
		if ( ! $file ) {
			return array(
				'ok'   => false,
				'code' => 'unavailable',
				'file' => array(),
			);
		}
		return array(
			'ok'   => true,
			'code' => '',
			'file' => $file,
		);
	}

	/**
	 * The record of the file just sent, from the thread the service answered with.
	 *
	 * @param mixed  $thread Decoded thread.
	 * @param string $name   File name sent.
	 * @return array<string, mixed>
	 */
	private static function newest_file( $thread, string $name ): array {
		$found = array();
		foreach ( is_array( $thread ) && is_array( $thread['messages'] ?? null ) ? $thread['messages'] : array() as $message ) {
			foreach ( is_array( $message['files'] ?? null ) ? $message['files'] : array() as $file ) {
				if ( is_array( $file ) && ! empty( $file['id'] ) && ( $file['name'] ?? '' ) === $name ) {
					$found = array(
						'id'    => (string) $file['id'],
						'name'  => (string) $file['name'],
						'mime'  => (string) ( $file['mime'] ?? '' ),
						'size'  => (int) ( $file['size'] ?? 0 ),
						'state' => (string) ( $file['state'] ?? '' ),
					);
				}
			}
		}
		return $found;
	}

	/**
	 * A fresh signed link for one file of a conversation, or '' when it is not (or no longer)
	 * served: held, refused, or gone.
	 *
	 * @param array<string, mixed> $conversation WordPress conversation row.
	 * @param string               $file_id      Service file id.
	 * @return string
	 */
	public static function fresh_link( array $conversation, string $file_id ): string {
		$id    = (string) ( $conversation['engine_conversation'] ?? '' );
		$token = (string) ( $conversation['engine_token'] ?? '' );
		if ( '' === $id || '' === $token || '' === $file_id ) {
			return '';
		}
		$response = wp_remote_get(
			self::base() . '/v1/public/chat/' . rawurlencode( self::key() ) . '/conversations/' . rawurlencode( $id ) . '/messages?after=0',
			array(
				'timeout' => 15,
				'headers' => array(
					'Origin'            => untrailingslashit( home_url() ),
					'X-Zinn-Chat-Token' => $token,
				),
			)
		);
		if ( is_wp_error( $response ) || 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			return '';
		}
		$thread = json_decode( (string) wp_remote_retrieve_body( $response ), true );
		foreach ( is_array( $thread ) && is_array( $thread['messages'] ?? null ) ? $thread['messages'] : array() as $message ) {
			foreach ( is_array( $message['files'] ?? null ) ? $message['files'] : array() as $file ) {
				if ( is_array( $file ) && ( $file['id'] ?? '' ) === $file_id && 'ready' === ( $file['state'] ?? '' ) ) {
					$url = (string) ( $file['url'] ?? '' );
					if ( '' !== $url && 0 !== strpos( $url, 'http' ) ) {
						$url = self::base() . $url;
					}
					return 0 === strpos( $url, self::base() ) ? $url : '';
				}
			}
		}
		return '';
	}

	/**
	 * The files of a stored message (its `files` column), as records.
	 *
	 * @param array<string, mixed> $row Message row.
	 * @return array<int, array<string, mixed>>
	 */
	public static function files_of( array $row ): array {
		if ( empty( $row['files'] ) ) {
			return array();
		}
		$decoded = json_decode( (string) $row['files'], true );
		return is_array( $decoded ) ? array_values( array_filter( $decoded, 'is_array' ) ) : array();
	}
}
