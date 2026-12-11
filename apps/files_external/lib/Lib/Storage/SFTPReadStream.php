<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2020 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Files_External\Lib\Storage;

use Icewind\Streams\File;
use phpseclib3\Net\SSH2;

class SFTPReadStream implements File {
	use SFTPReflection;

	/** @var resource */
	public $context;

	/** @var \phpseclib3\Net\SFTP */
	private $sftp;

	/** @var string */
	private $handle;

	/** @var int */
	private $internalPosition = 0;

	/** @var int */
	private $readPosition = 0;

	/** @var bool */
	private $eof = false;

	private $buffer = '';
	private bool $pendingRead = false;
	private int $size = 0;

	public static function register($protocol = 'sftpread') {
		if (in_array($protocol, stream_get_wrappers(), true)) {
			return false;
		}
		return stream_wrapper_register($protocol, get_called_class());
	}

	/**
	 * Load the source from the stream context and return the context options
	 *
	 * @throws \BadMethodCallException
	 */
	protected function loadContext(string $name) {
		$context = stream_context_get_options($this->context);
		if (isset($context[$name])) {
			$context = $context[$name];
		} else {
			throw new \BadMethodCallException('Invalid context, "' . $name . '" options not set');
		}
		if (isset($context['session']) && $context['session'] instanceof \phpseclib3\Net\SFTP) {
			$this->sftp = $context['session'];
		} else {
			throw new \BadMethodCallException('Invalid context, session not set');
		}
		if (isset($context['size'])) {
			$this->size = $context['size'];
		}
		return $context;
	}

	#[\Override]
	public function stream_open($path, $mode, $options, &$opened_path) {
		[, $path] = explode('://', $path);
		$path = '/' . ltrim($path);
		$path = str_replace('//', '/', $path);

		$this->loadContext('sftp');

		if (!($this->getSftpProperty($this->sftp, 'bitmap') & SSH2::MASK_LOGIN)) {
			return false;
		}

		$remote_file = $this->sftp->realpath($path);
		if ($remote_file === false) {
			return false;
		}

		$packet = pack('Na*N2', strlen($remote_file), $remote_file, NET_SFTP_OPEN_READ, 0);
		$this->invokeSftp($this->sftp, 'send_sftp_packet', [NET_SFTP_OPEN, $packet]);

		$response = $this->invokeSftp($this->sftp, 'get_sftp_packet');
		switch ($this->getSftpProperty($this->sftp, 'packet_type')) {
			case NET_SFTP_HANDLE:
				$this->handle = substr($response, 4);
				break;
			case NET_SFTP_STATUS: // presumably SSH_FX_NO_SUCH_FILE or SSH_FX_PERMISSION_DENIED
				$this->invokeSftp($this->sftp, 'logError', [$response]);
				return false;
			default:
				user_error('Expected SSH_FXP_HANDLE or SSH_FXP_STATUS');
				return false;
		}

		return true;
	}

	#[\Override]
	public function stream_seek($offset, $whence = SEEK_SET) {
		switch ($whence) {
			case SEEK_SET:
				$this->seekTo($offset);
				break;
			case SEEK_CUR:
				$this->seekTo($this->readPosition + $offset);
				break;
			case SEEK_END:
				$this->seekTo($this->size + $offset);
				break;
		}
		return true;
	}

	private function seekTo(int $offset): void {
		$this->internalPosition = $offset;
		$this->readPosition = $offset;
		$this->buffer = '';
		// a previous read may have reached the end of the file, reading from the new position has to work again
		$this->eof = false;
		// collect the outstanding read-ahead for the old position; the next stream_read() requests the new one
		if ($this->pendingRead) {
			$this->invokeSftp($this->sftp, 'get_sftp_packet');
			$this->pendingRead = false;
		}
	}

	#[\Override]
	public function stream_tell() {
		return $this->readPosition;
	}

	#[\Override]
	public function stream_read($count) {
		if (!$this->eof && strlen($this->buffer) < $count) {
			// the first READ is only sent here, not in stream_open()/seekTo(): phpseclib >= 3.0.59 discards outstanding
			// replies in every public SFTP call, and callers stat the file between fopen() and the first fread()
			if (!$this->pendingRead) {
				$this->request_chunk(256 * 1024);
			}
			$chunk = $this->read_chunk();
			$this->buffer .= $chunk;
			if (!$this->eof) {
				$this->request_chunk(256 * 1024);
			}
		}

		$data = substr($this->buffer, 0, $count);
		$this->buffer = substr($this->buffer, $count);
		$this->readPosition += strlen($data);

		return $data;
	}

	private function request_chunk(int $size) {
		$packet = pack('Na*N3', strlen($this->handle), $this->handle, $this->internalPosition / 4294967296, $this->internalPosition, $size);
		$this->pendingRead = true;
		try {
			$this->invokeSftp($this->sftp, 'send_sftp_packet', [NET_SFTP_READ, $packet]);
			return true;
		} catch (\Throwable) {
			return false;
		}
	}

	private function read_chunk() {
		$this->pendingRead = false;
		$response = $this->invokeSftp($this->sftp, 'get_sftp_packet');

		switch ($this->getSftpProperty($this->sftp, 'packet_type')) {
			case NET_SFTP_DATA:
				$temp = substr($response, 4);
				$len = strlen($temp);
				$this->internalPosition += $len;
				return $temp;
			case NET_SFTP_STATUS:
				[1 => $status] = unpack('N', substr($response, 0, 4));
				if ($status === NET_SFTP_STATUS_EOF) {
					$this->eof = true;
				}
				return '';
			default:
				return '';
		}
	}

	#[\Override]
	public function stream_write($data) {
		return false;
	}

	#[\Override]
	public function stream_set_option($option, $arg1, $arg2) {
		return false;
	}

	#[\Override]
	public function stream_truncate($size) {
		return false;
	}

	#[\Override]
	public function stream_stat() {
		return false;
	}

	#[\Override]
	public function stream_lock($operation) {
		return false;
	}

	#[\Override]
	public function stream_flush() {
		return false;
	}

	#[\Override]
	public function stream_eof() {
		return $this->eof;
	}

	#[\Override]
	public function stream_close() {
		// we still have a read request incoming that needs to be handled before we can close
		if ($this->pendingRead) {
			$this->invokeSftp($this->sftp, 'get_sftp_packet');
		}
		if (!$this->invokeSftp($this->sftp, 'close_handle', [$this->handle])) {
			return false;
		}
		return true;
	}
}
