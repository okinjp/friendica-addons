<?php

declare(strict_types=1);

namespace Friendica\Addon\MediaProxy\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../mediaproxy.php';

/**
 * Covers the pure rewriting helpers. The hook handler itself needs
 * a bootstrapped Friendica (config, DBA) and is verified in the lab
 * instead.
 */
final class MediaProxyRewriteTest extends TestCase
{
	private const BASE = 'https://friendica.example';
	private const PROXY = 'https://media.example.com/proxy';

	private function settings(array $overrides = []): array
	{
		return array_merge([
			'proxy_url'          => self::PROXY,
			'mode'               => 'hybrid',
			'animated_max_bytes' => 1048576,
			'include_sensitive'  => false,
			'public_only'        => true,
			'base_url'           => self::BASE,
		], $overrides);
	}

	private function media(array $overrides = []): array
	{
		return array_merge([
			'id'       => 42,
			'type'     => 1,
			'url'      => 'https://remote.example/files/cat.gif',
			'preview'  => '',
			'mimetype' => 'image/gif',
			'size'     => 4400000,
		], $overrides);
	}

	public function testNormalizeProxyUrl(): void
	{
		self::assertSame(self::PROXY, mediaproxy_normalize_proxy_url(self::PROXY . '/'));
		self::assertSame(self::PROXY, mediaproxy_normalize_proxy_url('  ' . self::PROXY . '  '));
		self::assertSame('', mediaproxy_normalize_proxy_url(''));
		self::assertSame('', mediaproxy_normalize_proxy_url('http://media.example.com/proxy'));
		self::assertSame('', mediaproxy_normalize_proxy_url('media.example.com/proxy'));
		self::assertSame('', mediaproxy_normalize_proxy_url('https://user:pass@media.example.com/proxy'));
		self::assertSame('', mediaproxy_normalize_proxy_url('https://media.example.com/proxy?x=1'));
	}

	public function testItemEligible(): void
	{
		// Item::PUBLIC = 0, PRIVATE = 1, UNLISTED = 2.
		self::assertTrue(mediaproxy_item_eligible(['private' => 0, 'sensitive' => false], $this->settings()));
		self::assertFalse(mediaproxy_item_eligible(['private' => 1, 'sensitive' => false], $this->settings()));
		self::assertFalse(mediaproxy_item_eligible(['private' => 2, 'sensitive' => false], $this->settings()));
		self::assertTrue(mediaproxy_item_eligible(['private' => 2, 'sensitive' => false], $this->settings(['public_only' => false])));
		// Private stays excluded even with public_only off.
		self::assertFalse(mediaproxy_item_eligible(['private' => 1, 'sensitive' => false], $this->settings(['public_only' => false])));
		self::assertFalse(mediaproxy_item_eligible(['private' => 0, 'sensitive' => true], $this->settings()));
		self::assertTrue(mediaproxy_item_eligible(['private' => 0, 'sensitive' => true], $this->settings(['include_sensitive' => true])));
	}

	public function testChooseFormHybrid(): void
	{
		// Large animated GIF becomes a static thumbnail.
		self::assertSame('static', mediaproxy_choose_form($this->media(), $this->settings()));
		// Small animated GIF keeps its animation.
		self::assertSame('image', mediaproxy_choose_form($this->media(['size' => 500000]), $this->settings()));
		// Exactly at the limit still keeps animation.
		self::assertSame('image', mediaproxy_choose_form($this->media(['size' => 1048576]), $this->settings()));
		// Unknown size counts as large.
		self::assertSame('static', mediaproxy_choose_form($this->media(['size' => 0]), $this->settings()));
		// Still images take the static form regardless of size.
		self::assertSame('static', mediaproxy_choose_form($this->media(['mimetype' => 'image/jpeg', 'size' => 1000]), $this->settings()));
	}

	public function testChooseFormModes(): void
	{
		self::assertSame('static', mediaproxy_choose_form($this->media(['size' => 10]), $this->settings(['mode' => 'static'])));
		self::assertSame('image', mediaproxy_choose_form($this->media(), $this->settings(['mode' => 'image'])));
		self::assertSame('image', mediaproxy_choose_form($this->media(['mimetype' => 'image/png']), $this->settings(['mode' => 'image'])));
	}

	public function testChooseFormRejects(): void
	{
		self::assertNull(mediaproxy_choose_form($this->media(['type' => 2]), $this->settings()));
		self::assertNull(mediaproxy_choose_form($this->media(['url' => '/photo/abc-0.jpg']), $this->settings()));
		self::assertNull(mediaproxy_choose_form($this->media(['preview' => self::BASE . '/photo/abc-1.jpg']), $this->settings()));
		self::assertNull(mediaproxy_choose_form($this->media(['preview' => '/photo/abc-1.jpg']), $this->settings()));
		// A remote preview (Mastodon thumbnail) does not block rewriting.
		self::assertSame('static', mediaproxy_choose_form($this->media(['preview' => 'https://remote.example/thumb.jpg']), $this->settings()));
	}

	public function testProxyUrlFor(): void
	{
		self::assertSame(
			self::PROXY . '/static.webp?url=https%3A%2F%2Fremote.example%2Ffiles%2Fcat.gif&static=1',
			mediaproxy_proxy_url_for(self::PROXY, 'static', 'https://remote.example/files/cat.gif')
		);
		self::assertSame(
			self::PROXY . '/image.webp?url=https%3A%2F%2Fremote.example%2Ffiles%2Fcat.gif',
			mediaproxy_proxy_url_for(self::PROXY, 'image', 'https://remote.example/files/cat.gif')
		);
	}

	public function testExtractPreviewIds(): void
	{
		$html = '<p>x</p>'
			. '<img src="' . self::BASE . '/photo/preview/640/42" alt="" />'
			. '<img src="/photo/preview/43" />'
			. '<img src="https://other.example/photo/preview/640/44" />'
			. '<img src="' . self::BASE . '/photo/preview/640/45?blur=1" />'
			. '<img src="' . self::BASE . '/photo/media/640/46" />'
			. '<img src="' . self::BASE . '/photo/preview/640/42" />';

		self::assertSame([42, 43], mediaproxy_extract_preview_ids($html, self::BASE));
		self::assertSame([], mediaproxy_extract_preview_ids('<p>no images</p>', self::BASE));
	}

	public function testRewriteHtml(): void
	{
		$html = '<a href="' . self::BASE . '/photo/media/42">'
			. '<img src="' . self::BASE . '/photo/preview/640/42" alt="cat" /></a>';

		$out = mediaproxy_rewrite_html($html, [42 => $this->media()], $this->settings());

		self::assertStringContainsString(
			'src="' . self::PROXY . '/static.webp?url=https%3A%2F%2Fremote.example%2Ffiles%2Fcat.gif&amp;static=1"',
			$out
		);
		// Fallback to the original preview URL.
		self::assertStringContainsString("this.src='" . self::BASE . "/photo/preview/640/42'", $out);
		self::assertStringContainsString('data-mediaproxy="1"', $out);
		// The full-size link is untouched.
		self::assertStringContainsString('href="' . self::BASE . '/photo/media/42"', $out);
	}

	public function testRewriteHtmlSmallAnimationUsesImageForm(): void
	{
		$html = '<img src="/photo/preview/640/42" />';
		$out  = mediaproxy_rewrite_html($html, [42 => $this->media(['size' => 1000])], $this->settings());

		self::assertStringContainsString('/image.webp?url=', $out);
		self::assertStringNotContainsString('static=1', $out);
	}

	public function testRewriteHtmlIsIdempotent(): void
	{
		$html  = '<img src="' . self::BASE . '/photo/preview/640/42" />';
		$once  = mediaproxy_rewrite_html($html, [42 => $this->media()], $this->settings());
		$twice = mediaproxy_rewrite_html($once, [42 => $this->media()], $this->settings());

		self::assertSame($once, $twice);
	}

	public function testRewriteHtmlKeepsExistingOnerror(): void
	{
		$html = '<img src="' . self::BASE . '/photo/preview/640/42" onerror="this.src=\'/fallback.png\'" />';
		$out  = mediaproxy_rewrite_html($html, [42 => $this->media()], $this->settings());

		self::assertStringContainsString('/static.webp?url=', $out);
		self::assertSame(1, substr_count($out, 'onerror='));
		self::assertStringContainsString("this.src='/fallback.png'", $out);
	}

	public function testRewriteHtmlSkipsUnknownAndIneligible(): void
	{
		$html = '<img src="' . self::BASE . '/photo/preview/640/99" />'
			. '<img src="' . self::BASE . '/photo/preview/640/42?blur=1" />'
			. '<img src="https://remote.example/direct.jpg" />';

		$out = mediaproxy_rewrite_html($html, [42 => $this->media()], $this->settings());
		self::assertSame($html, $out);
	}

	public function testRewriteHtmlDisabledWithoutProxy(): void
	{
		$html = '<img src="' . self::BASE . '/photo/preview/640/42" />';
		$out  = mediaproxy_rewrite_html($html, [42 => $this->media()], $this->settings(['proxy_url' => '']));

		self::assertSame($html, $out);
	}
}
