<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2016 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace Test\AppFramework\Http;

use OCP\AppFramework\Http;
use OCP\AppFramework\Http\FileDisplayResponse;
use OCP\AppFramework\Http\IOutput;
use OCP\Files\File;
use OCP\Files\SimpleFS\ISimpleFile;

class FileDisplayResponseTest extends \Test\TestCase {
	private FileDisplayResponse $response;

	#[\Override]
	protected function setUp(): void {
		parent::setUp();

		/* This needs to be configured before calling the constructor */
		$this->getAutoMock(File::class)->expects($this->once())
			->method('getETag')
			->willReturn('myETag');
		$this->getAutoMock(File::class)->expects($this->once())
			->method('getName')
			->willReturn('myFileName');
		$this->getAutoMock(File::class)->expects($this->once())
			->method('getMTime')
			->willReturn(1464825600);

		$this->response = $this->createInstanceWithMocks(
			FileDisplayResponse::class,
			[
				/* This parameter is a union type so we have to specify which class to mock */
				'file' => $this->getAutoMock(File::class),
			],
		);
	}

	public function testHeader(): void {
		$headers = $this->response->getHeaders();
		$this->assertArrayHasKey('Content-Disposition', $headers);
		$this->assertSame('inline; filename=myFileName', $headers['Content-Disposition']);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider('filenameEncodingProvider')]
	public function testFilenameEncoding(string $filename, string $expectedDisposition): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->method('getETag')->willReturn('myETag');
		$file->method('getName')->willReturn($filename);
		$file->method('getMTime')->willReturn(1464825600);

		$response = new FileDisplayResponse($file);
		$headers = $response->getHeaders();

		$this->assertSame($expectedDisposition, $headers['Content-Disposition']);
	}

	public static function filenameEncodingProvider(): array {
		return [
			'percent sequence' => ['100%25.png', 'inline; filename=100_25.png; filename*=utf-8\'\'100%2525.png'],
			'quotes' => ['"quoted".png', 'inline; filename="\"quoted\".png"'],
			'non-ASCII' => ['Grüße.png', 'inline; filename=Grusse.png; filename*=utf-8\'\'Gr%C3%BC%C3%9Fe.png'],
			'slash from transliteration' => ['½.png', 'inline; filename=" 1_2.png"; filename*=utf-8\'\'%C2%BD.png'],
			'backslash from transliteration' => ['a＼b.txt', 'inline; filename=a_b.txt; filename*=utf-8\'\'a%EF%BC%BCb.txt'],
			'nothing left after transliteration' => ["\u{0301}", 'inline; filename=_; filename*=utf-8\'\'%CC%81'],
			'only percent' => ['%', 'inline; filename=_; filename*=utf-8\'\'%25'],
			'control character' => ["a\x01b.txt", 'inline; filename=a_b.txt; filename*=utf-8\'\'a%01b.txt'],
			'path separators' => ['a/b\\c.txt', 'inline; filename=a-b-c.txt'],
		];
	}

	public function testETag(): void {
		$this->assertSame('myETag', $this->response->getETag());
	}

	public function testLastModified(): void {
		$lastModified = $this->response->getLastModified();
		$this->assertNotNull($lastModified);
		$this->assertSame(1464825600, $lastModified->getTimestamp());
	}

	public function test304(): void {
		$output = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();

		$output->expects($this->any())
			->method('getHttpResponseCode')
			->willReturn(Http::STATUS_NOT_MODIFIED);
		$output->expects($this->never())
			->method('setOutput');
		$this->getAutoMock(File::class)->expects($this->never())
			->method('getContent');

		$this->response->callback($output);
	}

	public function testNon304(): void {
		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, 'my data');
		rewind($resource);

		$this->getAutoMock(File::class)->expects($this->once())
			->method('fopen')
			->willReturn($resource);
		$this->getAutoMock(File::class)->expects($this->any())
			->method('getSize')
			->willReturn(7);

		$output = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();
		$output->expects($this->once())
			->method('getHttpResponseCode')
			->willReturn(Http::STATUS_OK);
		$output->expects($this->once())
			->method('setReadFile')
			->with($this->equalTo($resource));
		$output->expects($this->once())
			->method('setHeader')
			->with($this->equalTo('Content-Length: 7'));

		$this->response->callback($output);
	}

	public function testFileNotFound(): void {
		$this->getAutoMock(File::class)->expects($this->once())
			->method('fopen')
			->willReturn(false);

		$output = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();
		$output->expects($this->once())
			->method('getHttpResponseCode')
			->willReturn(Http::STATUS_OK);
		$output->expects($this->once())
			->method('setHttpResponseCode')
			->with($this->equalTo(Http::STATUS_NOT_FOUND));
		$output->expects($this->once())
			->method('setOutput')
			->with($this->equalTo(''));

		$this->response->callback($output);
	}

	public function testSimpleFileNotFound(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->expects($this->once())
			->method('getETag')
			->willReturn('myETag');
		$file->expects($this->once())
			->method('getName')
			->willReturn('myFileName');
		$file->expects($this->once())
			->method('getMTime')
			->willReturn(1464825600);
		$file->expects($this->once())
			->method('read')
			->willReturn(false);

		$response = new FileDisplayResponse($file);

		$output = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();
		$output->expects($this->once())
			->method('getHttpResponseCode')
			->willReturn(Http::STATUS_OK);
		$output->expects($this->once())
			->method('setHttpResponseCode')
			->with($this->equalTo(Http::STATUS_NOT_FOUND));
		$output->expects($this->once())
			->method('setOutput')
			->with($this->equalTo(''));

		$response->callback($output);
	}

	public function testSimpleFile(): void {
		$file = $this->createMock(ISimpleFile::class);
		$file->expects($this->once())
			->method('getETag')
			->willReturn('myETag');
		$file->expects($this->once())
			->method('getName')
			->willReturn('myFileName');
		$file->expects($this->once())
			->method('getMTime')
			->willReturn(1464825600);

		$resource = fopen('php://memory', 'w+b');
		fwrite($resource, 'my data');
		rewind($resource);

		$file->expects($this->once())
			->method('read')
			->willReturn($resource);
		$file->expects($this->any())
			->method('getSize')
			->willReturn(7);

		$response = new FileDisplayResponse($file);

		$output = $this->getMockBuilder(IOutput::class)
			->disableOriginalConstructor()
			->getMock();
		$output->expects($this->once())
			->method('getHttpResponseCode')
			->willReturn(Http::STATUS_OK);
		$output->expects($this->once())
			->method('setReadFile')
			->with($this->equalTo($resource));
		$output->expects($this->once())
			->method('setHeader')
			->with($this->equalTo('Content-Length: 7'));

		$response->callback($output);
	}
}
