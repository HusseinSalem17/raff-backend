<?php

namespace App\Libraries;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;

final class RaffPhoneIdentity
{
    private const CERTIFICATES = 'https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com';

    public static function verifiedUser(string $token, string $project, string $phone): ?string
    {
        if ($token === '' || strlen($token) > 8192 || !preg_match('/^\+[1-9]\d{6,14}$/D', $phone)) {
            return null;
        }

        try {
            $cache = \Config\Services::cache();
            $certificates = $cache->get('raff_firebase_certificates');
            if (!is_array($certificates)) {
                $response = \Config\Services::curlrequest()->get(self::CERTIFICATES, [
                    'connect_timeout' => 3,
                    'timeout' => 5,
                ]);
                $certificates = json_decode($response->getBody(), true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($certificates) || $certificates === []) {
                    return null;
                }

                if (preg_match('/\bmax-age=(\d+)/i', $response->getHeaderLine('Cache-Control'), $ttl)) {
                    $seconds = min((int) $ttl[1], 3600);
                    if ($seconds > 0) {
                        $cache->save('raff_firebase_certificates', $certificates, $seconds);
                    }
                }
            }

            $keys = array_map(static fn (string $certificate): Key => new Key($certificate, 'RS256'), $certificates);
            $claims = JWT::decode($token, $keys);
        } catch (\Throwable $exception) {
            return null;
        }

        $subject = $claims->sub ?? null;
        $authTime = $claims->auth_time ?? null;
        if (($claims->aud ?? null) !== $project ||
            ($claims->iss ?? null) !== "https://securetoken.google.com/$project" ||
            ($claims->firebase->sign_in_provider ?? null) !== 'phone' ||
            ($claims->phone_number ?? null) !== $phone ||
            !is_int($claims->exp ?? null) ||
            !is_int($claims->iat ?? null) || $claims->iat > time() ||
            !is_int($authTime) || $authTime > time() ||
            !is_string($subject) || $subject === '' || strlen($subject) > 128) {
            return null;
        }

        return $subject;
    }
}
