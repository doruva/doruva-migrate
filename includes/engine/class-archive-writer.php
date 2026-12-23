<?php
/**
 * Resumable, streaming archive writer.
 *
 * @package Doruva\Migrate
 */

namespace Doruva\Migrate;

defined( 'ABSPATH' ) || exit;

// Exception messages are plain text. They are never echoed as HTML: the REST layer returns them as JSON and the admin UI renders them with textContent.
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

/**
 * Writes .doruva archives across many short requests.
 *
 * The complete writer state is a plain array that the caller persists between
 * requests. On every construction the file is truncated to the last committed
 * size, so a request that died half way never leaves garbage behind.
 */
class Archive_Writer {

	/**
	 * File handle.
	 *
	 * @var resource
	 */
	private $fh;

	/**
	 * Writer state.
	 *
	 * @var array
	 */
	private $state;

	/**
	 * Binary encryption key or null.
	 *
	 * @var string|null
	 */
	private $key;

	/**
	 * Create a new archive file and return the initial state.
	 *
	 * @param string      $path Archive path.
	 * @param string|null $key  Binary key (encryption) or null.
	 * @param string      $salt Salt used to derive the key.
	 * @return array
	 * @throws \RuntimeException When the file cannot be created.
	 */
	public static function create( $path, $key = null, $salt = '' ) {
		$fh = @fopen( $path, 'wb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			throw new \RuntimeException( 'Could not create the archive file.' );
		}
		$flags  = $key ? Archive_Format::FLAG_ENCRYPTED : 0;
		$salt   = $key ? str_pad( substr( $salt, 0, 16 ), 16, "\0" ) : str_repeat( "\0", 16 );
		$verify = $key ? Crypto::verifier( $key ) : str_repeat( "\0", 32 );
		$header = Archive_Format::MAGIC . chr( Archive_Format::VERSION ) . chr( $flags ) . $salt . $verify;
		$header = str_pad( $header, Archive_Format::HEADER_SIZE, "\0" );
		$written = fwrite( $fh, $header ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		if ( strlen( $header ) !== $written ) {
			throw new \RuntimeException( 'Could not write the archive header. The disk may be full.' );
		}

		return array(
			'path'      => $path,
			'size'      => Archive_Format::HEADER_SIZE,
			'entries'   => 0,
			'chain'     => '',
			'encrypted' => (bool) $key,
			'entry'     => null,
			'raw_total' => 0,
		);
	}

	/**
	 * Constructor.
	 *
	 * @param array       $state State from create() or state().
	 * @param string|null $key   Binary key when encrypted.
	 * @throws \RuntimeException When the file cannot be opened.
	 */
	public function __construct( array $state, $key = null ) {
		$this->state = $state;
		$this->key   = $state['encrypted'] ? $key : null;
		if ( $state['encrypted'] && ! $key ) {
			throw new \RuntimeException( 'Missing encryption key.' );
		}
		$this->fh = @fopen( $state['path'], 'r+b' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $this->fh ) {
			throw new \RuntimeException( 'Could not open the archive for writing.' );
		}
		ftruncate( $this->fh, $state['size'] );
		fseek( $this->fh, $state['size'] );
	}

	/**
	 * Current state, to be persisted by the caller.
	 *
	 * @return array
	 */
	public function state() {
		return $this->state;
	}

	/**
	 * Close the handle.
	 */
	public function close() {
		if ( $this->fh ) {
			fflush( $this->fh );
			fclose( $this->fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
			$this->fh = null;
		}
	}

	/**
	 * Raw write helper. Updates the committed size.
	 *
	 * @param string $bytes Bytes.
	 * @throws \RuntimeException On short writes (disk full).
	 */
	private function put( $bytes ) {
		$len     = strlen( $bytes );
		$written = fwrite( $this->fh, $bytes ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		if ( $written !== $len ) {
			throw new \RuntimeException( 'Could not write to the archive. The disk may be full.' );
		}
		$this->state['size'] += $len;
	}

	/**
	 * Begin a new entry.
	 *
	 * @param string $path      Relative path inside the archive.
	 * @param int    $size_hint Expected size (informational).
	 * @param int    $mtime     Modification time.
	 * @param bool   $compress  Whether to deflate blocks.
	 * @throws \RuntimeException When an entry is already open or the path is invalid.
	 */
	public function begin_entry( $path, $size_hint = 0, $mtime = 0, $compress = true ) {
		if ( null !== $this->state['entry'] ) {
			throw new \RuntimeException( 'An entry is already open.' );
		}
		$path = Archive_Format::safe_path( $path );
		if ( false === $path || strlen( $path ) > 65535 ) {
			throw new \RuntimeException( 'Invalid archive path.' );
		}
		$this->put( 'E' . pack( 'n', strlen( $path ) ) . $path . Archive_Format::u64( max( 0, (int) $size_hint ) ) . pack( 'N', max( 0, (int) $mtime ) ) );
		$this->state['chain'] = Archive_Format::chain( $this->state['chain'], 'E' . $path );
		$this->state['entry'] = array(
			'path'     => $path,
			'raw'      => 0,
			'compress' => (bool) $compress,
			'src_pos'  => 0,
		);
	}

	/**
	 * Write data to the open entry.
	 *
	 * @param string $data Data of any length.
	 */
	public function write( $data ) {
		$len = strlen( $data );
		for ( $i = 0; $i < $len; $i += Archive_Format::BLOCK_SIZE ) {
			$this->write_block( substr( $data, $i, Archive_Format::BLOCK_SIZE ) );
		}
	}

	/**
	 * Write one block.
	 *
	 * @param string $raw Raw bytes (at most BLOCK_SIZE).
	 */
	private function write_block( $raw ) {
		if ( '' === $raw ) {
			return;
		}
		$flags   = 0;
		$payload = $raw;
		if ( $this->state['entry']['compress'] && strlen( $raw ) > 128 ) {
			$deflated = gzdeflate( $raw, 3 );
			if ( false !== $deflated && strlen( $deflated ) < strlen( $raw ) ) {
				$payload = $deflated;
				$flags  |= Archive_Format::BLOCK_DEFLATE;
			}
		}
		if ( $this->key ) {
			$payload = Crypto::encrypt( $payload, $this->key );
			$flags  |= Archive_Format::BLOCK_ENCRYPT;
		}
		$crc = crc32( $raw );
		$this->put( 'B' . chr( $flags ) . pack( 'N', strlen( $payload ) ) . pack( 'N', strlen( $raw ) ) . pack( 'N', $crc ) . $payload );
		$this->state['chain']           = Archive_Format::chain( $this->state['chain'], sprintf( '%08x', $crc ) . ':' . strlen( $raw ) );
		$this->state['entry']['raw']   += strlen( $raw );
		$this->state['raw_total']      += strlen( $raw );
	}

	/**
	 * Close the open entry.
	 */
	public function end_entry() {
		if ( null === $this->state['entry'] ) {
			return;
		}
		$this->put( 'Z' . Archive_Format::u64( $this->state['entry']['raw'] ) );
		$this->state['chain'] = Archive_Format::chain( $this->state['chain'], 'Z' . $this->state['entry']['raw'] );
		$this->state['entry'] = null;
		++$this->state['entries'];
	}

	/**
	 * Whether an entry is open.
	 *
	 * @return bool
	 */
	public function in_entry() {
		return null !== $this->state['entry'];
	}

	/**
	 * Add a file (or continue adding it) until done or the deadline passes.
	 *
	 * @param string $abs      Absolute source path.
	 * @param string $rel      Archive path.
	 * @param float  $deadline microtime(true) deadline.
	 * @return bool True when the file is completely added.
	 */
	public function add_file( $abs, $rel, $deadline ) {
		if ( null === $this->state['entry'] ) {
			$size  = @filesize( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$mtime = @filemtime( $abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			$this->begin_entry( $rel, $size ? $size : 0, $mtime ? $mtime : 0, Archive_Format::is_compressible( $rel ) );
		}
		$fh = @fopen( $abs, 'rb' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen, WordPress.PHP.NoSilencedErrors.Discouraged
		if ( ! $fh ) {
			// File vanished or became unreadable: close it as an empty entry.
			$this->end_entry();
			return true;
		}
		if ( $this->state['entry']['src_pos'] > 0 ) {
			fseek( $fh, $this->state['entry']['src_pos'] );
		}
		while ( ! feof( $fh ) ) {
			$chunk = fread( $fh, Archive_Format::BLOCK_SIZE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$this->write_block( $chunk );
			$this->state['entry']['src_pos'] += strlen( $chunk );
			if ( microtime( true ) > $deadline && ! feof( $fh ) ) {
				fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return false;
			}
		}
		fclose( $fh ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		$this->end_entry();
		return true;
	}

	/**
	 * Write the manifest and trailer. After this the archive is complete.
	 *
	 * @param array $manifest Manifest data. 'checksum' and 'entries' are filled in here.
	 * @return array The final manifest.
	 */
	public function finish( array $manifest ) {
		$this->end_entry();
		$manifest['checksum']      = $this->state['chain'];
		$manifest['entries']       = $this->state['entries'];
		$manifest['content_bytes'] = $this->state['raw_total'];
		$offset                    = $this->state['size'];
		$json                      = json_encode( $manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode

		$name = Archive_Format::MANIFEST_NAME;
		$this->put( 'E' . pack( 'n', strlen( $name ) ) . $name . Archive_Format::u64( strlen( $json ) ) . pack( 'N', time() ) );
		$this->put( 'B' . chr( 0 ) . pack( 'N', strlen( $json ) ) . pack( 'N', strlen( $json ) ) . pack( 'N', crc32( $json ) ) . $json );
		$this->put( 'Z' . Archive_Format::u64( strlen( $json ) ) );

		$trailer = Archive_Format::TRAILER_MAGIC . Archive_Format::u64( $offset ) . Archive_Format::u64( $this->state['entries'] ) . str_pad( $this->state['chain'], 40, '0' );
		$this->put( str_pad( $trailer, Archive_Format::TRAILER_SIZE, "\0" ) );
		fflush( $this->fh );
		return $manifest;
	}
}
