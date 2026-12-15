<?php

namespace App\Domain\Channels;

/** Webhook verification and request signing, exactly as each provider documents it. Always on the raw body. */
final class Signatures
{
    /** X-Shopify-Hmac-Sha256: base64 HMAC-SHA256 of the raw body, keyed with the app's client secret. */
    public static function shopifyWebhookValid(string $rawBody, string $header, string $secret): bool
    {
        if ($header === '' || $secret === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $rawBody, $secret, true)), $header);
    }

    /** Authorization: lowercase hex HMAC-SHA256 of app_key followed by the raw body, keyed with the app secret. */
    public static function tiktokWebhookValid(string $rawBody, string $header, string $appKey, string $appSecret): bool
    {
        if ($header === '' || $appSecret === '') {
            return false;
        }

        return hash_equals(hash_hmac('sha256', $appKey.$rawBody, $appSecret), $header);
    }

    /**
     * TikTok Shop API `sign`: path, then query params sorted by key as key+value (sign and access tokens excluded,
     * arrays skipped), then the body for non-multipart requests, wrapped in the app secret on both sides.
     *
     * @param  array<string, scalar|array<mixed>>  $query
     */
    public static function tiktokRequestSign(string $path, array $query, string $body, string $appSecret): string
    {
        unset($query['sign'], $query['access_token'], $query['x-tts-access-token']);
        ksort($query);
        $params = '';
        foreach ($query as $key => $value) {
            if (! is_array($value)) {
                $params .= $key.$value;
            }
        }

        return hash_hmac('sha256', $appSecret.$path.$params.$body.$appSecret, $appSecret);
    }
}
