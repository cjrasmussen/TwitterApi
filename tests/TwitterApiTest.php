<?php

namespace cjrasmussen\TwitterApi\Tests;

use cjrasmussen\TwitterApi\TwitterApi;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;

final class TwitterApiTest extends TestCase
{
	public function testParsesRequestTokenResponse(): void
	{
		$response = $this->invokePrivateMethod(
			'parseOauthTokenResponse',
			'oauth_token=request-token&oauth_token_secret=request-secret&oauth_callback_confirmed=true'
		);

		self::assertSame('request-token', $response->oauth_token);
		self::assertSame('request-secret', $response->oauth_token_secret);
		self::assertSame('true', $response->oauth_callback_confirmed);
	}

	public function testParsesAccessTokenResponseAndRetainsAdditionalFields(): void
	{
		$response = $this->invokePrivateMethod(
			'parseOauthRequestResponse',
			'oauth_token=access-token&oauth_token_secret=access-secret&user_id=123&screen_name=TestUser&extra_field=available'
		);

		self::assertSame('access-token', $response->oauth_token);
		self::assertSame('access-secret', $response->oauth_token_secret);
		self::assertSame('123', $response->user_id);
		self::assertSame('TestUser', $response->screen_name);
		self::assertSame('available', $response->extra_field);
	}

	public function testDecodesEncodedResponseValues(): void
	{
		$response = $this->invokePrivateMethod(
			'parseOauthRequestResponse',
			'oauth_token=token%2Fvalue&oauth_token_secret=secret%2Bvalue&screen_name=Test+User'
		);

		self::assertSame('token/value', $response->oauth_token);
		self::assertSame('secret+value', $response->oauth_token_secret);
		self::assertSame('Test User', $response->screen_name);
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function invalidTokenResponses(): iterable
	{
		yield 'missing token' => ['oauth_token_secret=secret'];
		yield 'missing secret' => ['oauth_token=token'];
		yield 'empty token' => ['oauth_token=&oauth_token_secret=secret'];
		yield 'empty secret' => ['oauth_token=token&oauth_token_secret='];
		yield 'array token' => ['oauth_token%5B%5D=token&oauth_token_secret=secret'];
		yield 'array secret' => ['oauth_token=token&oauth_token_secret%5B%5D=secret'];
	}

	#[DataProvider('invalidTokenResponses')]
	public function testRejectsInvalidTokenResponses(string $response): void
	{
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Twitter returned an invalid OAuth token response.');

		$this->invokePrivateMethod('parseOauthTokenResponse', $response);
	}

	private function invokePrivateMethod(string $method, string $response): object
	{
		$api = new TwitterApi('consumer-key', 'consumer-secret');
		$reflectionMethod = new ReflectionMethod(TwitterApi::class, $method);

		return $reflectionMethod->invoke($api, $response);
	}
}
