<?php

namespace App\Services;

use App\Models\Client;
use App\Models\PasskeyCredential;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PasskeyService
{
    private const REG_SESSION_KEY = 'passkey_reg_challenge';
    private const AUTH_SESSION_KEY = 'passkey_auth_challenge';
    private const CHALLENGE_TTL_SECONDS = 300;

    public function resolveRpId(Request $request): string
    {
        return trim((string) (config('services.passkey.rp_id') ?: $request->getHost()));
    }

    public function resolveOrigin(Request $request): string
    {
        return rtrim((string) (config('services.passkey.origin') ?: $request->getSchemeAndHttpHost()), '/');
    }

    /**
     * @return array<string, mixed>
     */
    public function beginRegistration(Client $client, Request $request): array
    {
        $challenge = $this->base64UrlEncode(random_bytes(32));
        $rpId = $this->resolveRpId($request);
        $origin = $this->resolveOrigin($request);

        $request->session()->put(self::REG_SESSION_KEY, [
            'challenge' => $challenge,
            'client_id' => $client->id,
            'rp_id' => $rpId,
            'origin' => $origin,
            'expires_at' => now()->addSeconds(self::CHALLENGE_TTL_SECONDS)->timestamp,
        ]);

        $excludeCredentials = $client->passkeys()
            ->get(['credential_id', 'transports'])
            ->map(function (PasskeyCredential $cred): array {
                $entry = [
                    'type' => 'public-key',
                    'id' => $cred->credential_id,
                ];
                if (is_array($cred->transports) && ! empty($cred->transports)) {
                    $entry['transports'] = array_values($cred->transports);
                }

                return $entry;
            })
            ->all();

        return [
            'rp' => [
                'name' => (string) config('app.name', 'Q4I Comms'),
                'id' => $rpId,
            ],
            'user' => [
                'id' => $this->base64UrlEncode((string) $client->id),
                'name' => $client->email,
                'displayName' => $client->name,
            ],
            'challenge' => $challenge,
            'pubKeyCredParams' => [
                ['type' => 'public-key', 'alg' => -7],   // ES256 (P-256)
                ['type' => 'public-key', 'alg' => -257], // RS256
            ],
            'timeout' => 60000,
            'attestation' => 'none',
            'excludeCredentials' => $excludeCredentials,
            'authenticatorSelection' => [
                'residentKey' => 'preferred',
                'requireResidentKey' => false,
                'userVerification' => 'preferred',
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function completeRegistration(Client $client, Request $request, array $payload): PasskeyCredential
    {
        $state = $request->session()->pull(self::REG_SESSION_KEY);
        if (! is_array($state) || (int) ($state['client_id'] ?? 0) !== (int) $client->id) {
            throw new RuntimeException('Passkey registration session expired. Please try again.');
        }

        if (time() > (int) ($state['expires_at'] ?? 0)) {
            throw new RuntimeException('Passkey registration challenge timed out. Please try again.');
        }

        $response = $payload['response'] ?? [];
        if (! is_array($response)) {
            throw new RuntimeException('Invalid passkey attestation payload.');
        }

        $clientDataRaw = $this->base64UrlDecode((string) ($response['clientDataJSON'] ?? ''));
        $clientData = json_decode($clientDataRaw, true);
        if (! is_array($clientData)) {
            throw new RuntimeException('Invalid clientDataJSON in passkey registration.');
        }

        if (($clientData['type'] ?? '') !== 'webauthn.create') {
            throw new RuntimeException('Unexpected WebAuthn ceremony type.');
        }
        if (! hash_equals((string) $state['challenge'], (string) ($clientData['challenge'] ?? ''))) {
            throw new RuntimeException('Passkey challenge mismatch.');
        }
        if (! $this->originMatches((string) $state['origin'], (string) ($clientData['origin'] ?? ''))) {
            throw new RuntimeException('Passkey origin verification failed.');
        }

        $attestationBytes = $this->base64UrlDecode((string) ($response['attestationObject'] ?? ''));
        $offset = 0;
        $attestation = $this->decodeCbor($attestationBytes, $offset);
        if (! is_array($attestation) || ! isset($attestation['authData']) || ! is_string($attestation['authData'])) {
            throw new RuntimeException('Missing authData in passkey attestation.');
        }

        $parsedAuth = $this->parseAuthData($attestation['authData'], requireAttestedCredential: true);
        $expectedRpHash = hash('sha256', (string) $state['rp_id'], true);
        if (! hash_equals($expectedRpHash, $parsedAuth['rpIdHash'])) {
            throw new RuntimeException('Passkey RP ID verification failed.');
        }
        if (($parsedAuth['flags'] & 0x01) === 0) {
            throw new RuntimeException('User presence flag was not asserted.');
        }

        [$publicKeyPem, $coseAlg] = $this->coseKeyToPem($parsedAuth['coseKey']);
        $credentialIdB64 = $this->base64UrlEncode($parsedAuth['credentialIdRaw']);
        $credHash = hash('sha256', $credentialIdB64);

        if (PasskeyCredential::query()->where('credential_hash', $credHash)->exists()) {
            throw new RuntimeException('This passkey is already registered.');
        }

        $transports = $payload['transports'] ?? ($response['transports'] ?? []);
        if (! is_array($transports)) {
            $transports = [];
        }
        $cleanTransports = array_values(array_unique(array_filter(array_map('strval', $transports))));

        $deviceName = trim((string) ($payload['device_name'] ?? ''));
        if ($deviceName === '') {
            $deviceName = $this->defaultDeviceName($request->userAgent());
        }

        return PasskeyCredential::create([
            'client_id' => $client->id,
            'credential_hash' => $credHash,
            'credential_id' => $credentialIdB64,
            'public_key_pem' => $publicKeyPem,
            'cose_alg' => $coseAlg,
            'sign_count' => $parsedAuth['signCount'],
            'transports' => $cleanTransports,
            'device_name' => mb_substr($deviceName, 0, 120),
            'created_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function beginLogin(?string $email, Request $request): array
    {
        $challenge = $this->base64UrlEncode(random_bytes(32));
        $rpId = $this->resolveRpId($request);
        $origin = $this->resolveOrigin($request);

        $request->session()->put(self::AUTH_SESSION_KEY, [
            'challenge' => $challenge,
            'rp_id' => $rpId,
            'origin' => $origin,
            'expires_at' => now()->addSeconds(self::CHALLENGE_TTL_SECONDS)->timestamp,
        ]);

        $allowCredentials = [];
        $cleanEmail = trim((string) $email);
        if ($cleanEmail !== '') {
            $client = Client::query()->where('email', $cleanEmail)->first();
            if ($client) {
                $allowCredentials = $client->passkeys()
                    ->get(['credential_id', 'transports'])
                    ->map(function (PasskeyCredential $cred): array {
                        $entry = [
                            'type' => 'public-key',
                            'id' => $cred->credential_id,
                        ];
                        if (is_array($cred->transports) && ! empty($cred->transports)) {
                            $entry['transports'] = array_values($cred->transports);
                        }

                        return $entry;
                    })
                    ->all();
            }
        }

        return [
            'challenge' => $challenge,
            'rpId' => $rpId,
            'timeout' => 60000,
            'userVerification' => 'preferred',
            'allowCredentials' => $allowCredentials,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function completeLogin(Request $request, array $payload): Client
    {
        $state = $request->session()->pull(self::AUTH_SESSION_KEY);
        if (! is_array($state)) {
            throw new RuntimeException('Passkey sign-in session expired. Please try again.');
        }

        if (time() > (int) ($state['expires_at'] ?? 0)) {
            throw new RuntimeException('Passkey sign-in challenge timed out. Please try again.');
        }

        $credentialIdB64 = trim((string) ($payload['id'] ?? ($payload['rawId'] ?? '')));
        if ($credentialIdB64 === '') {
            throw new RuntimeException('Missing passkey credential identifier.');
        }

        // Canonicalize base64url form regardless of padding sent by client
        $credentialIdCanonical = $this->base64UrlEncode($this->base64UrlDecode($credentialIdB64));
        $credHash = hash('sha256', $credentialIdCanonical);

        $response = $payload['response'] ?? [];
        if (! is_array($response)) {
            throw new RuntimeException('Invalid passkey assertion payload.');
        }

        $clientDataRaw = $this->base64UrlDecode((string) ($response['clientDataJSON'] ?? ''));
        $clientData = json_decode($clientDataRaw, true);
        if (! is_array($clientData)) {
            throw new RuntimeException('Invalid clientDataJSON in passkey sign-in.');
        }

        if (($clientData['type'] ?? '') !== 'webauthn.get') {
            throw new RuntimeException('Unexpected WebAuthn assertion type.');
        }
        if (! hash_equals((string) $state['challenge'], (string) ($clientData['challenge'] ?? ''))) {
            throw new RuntimeException('Passkey challenge mismatch.');
        }
        if (! $this->originMatches((string) $state['origin'], (string) ($clientData['origin'] ?? ''))) {
            throw new RuntimeException('Passkey origin verification failed.');
        }

        $authDataRaw = $this->base64UrlDecode((string) ($response['authenticatorData'] ?? ''));
        $parsedAuth = $this->parseAuthData($authDataRaw, requireAttestedCredential: false);
        $expectedRpHash = hash('sha256', (string) $state['rp_id'], true);
        if (! hash_equals($expectedRpHash, $parsedAuth['rpIdHash'])) {
            throw new RuntimeException('Passkey RP ID verification failed.');
        }
        if (($parsedAuth['flags'] & 0x01) === 0) {
            throw new RuntimeException('User presence check failed.');
        }

        $signatureRaw = $this->base64UrlDecode((string) ($response['signature'] ?? ''));

        return DB::transaction(function () use ($credHash, $authDataRaw, $clientDataRaw, $signatureRaw, $parsedAuth): Client {
            $credential = PasskeyCredential::query()
                ->where('credential_hash', $credHash)
                ->lockForUpdate()
                ->first();

            if (! $credential) {
                throw new RuntimeException('No matching passkey is registered on this portal.');
            }

            $client = Client::query()->find($credential->client_id);
            if (! $client) {
                throw new RuntimeException('Associated account could not be found.');
            }
            if ($client->status === 'suspended') {
                throw new RuntimeException('Your account has been suspended. Please contact support.');
            }

            $signedPayload = $authDataRaw.hash('sha256', $clientDataRaw, true);
            $normalizedSig = $this->normalizeSignature((int) $credential->cose_alg, $signatureRaw);

            $ok = openssl_verify($signedPayload, $normalizedSig, (string) $credential->public_key_pem, OPENSSL_ALGO_SHA256);
            if ($ok !== 1) {
                throw new RuntimeException('Passkey cryptographic signature verification failed.');
            }

            $incomingCount = (int) $parsedAuth['signCount'];
            $storedCount = (int) $credential->sign_count;
            if (($storedCount > 0 || $incomingCount > 0) && $incomingCount <= $storedCount) {
                throw new RuntimeException('Passkey signature counter anomaly detected.');
            }

            $credential->update([
                'sign_count' => $incomingCount,
                'last_used_at' => now(),
            ]);

            return $client;
        });
    }

    /**
     * @return array{rpIdHash: string, flags: int, signCount: int, credentialIdRaw?: string, coseKey?: array<mixed>}
     */
    protected function parseAuthData(string $authData, bool $requireAttestedCredential): array
    {
        if (strlen($authData) < 37) {
            throw new RuntimeException('Truncated WebAuthn authenticatorData.');
        }

        $rpIdHash = substr($authData, 0, 32);
        $flags = ord($authData[32]);
        $signCount = unpack('N', substr($authData, 33, 4))[1];

        $result = [
            'rpIdHash' => $rpIdHash,
            'flags' => $flags,
            'signCount' => $signCount,
        ];

        $hasAttested = ($flags & 0x40) !== 0;
        if ($requireAttestedCredential && ! $hasAttested) {
            throw new RuntimeException('Passkey registration missing attested credential data.');
        }

        if ($hasAttested) {
            if (strlen($authData) < 55) {
                throw new RuntimeException('Truncated attested credential data.');
            }
            $credIdLen = unpack('n', substr($authData, 53, 2))[1];
            if ($credIdLen <= 0 || strlen($authData) < 55 + $credIdLen) {
                throw new RuntimeException('Invalid credentialId length in authData.');
            }
            $credentialIdRaw = substr($authData, 55, $credIdLen);
            $offset = 55 + $credIdLen;
            $coseKey = $this->decodeCbor($authData, $offset);
            if (! is_array($coseKey)) {
                throw new RuntimeException('Invalid COSE_Key structure.');
            }

            $result['credentialIdRaw'] = $credentialIdRaw;
            $result['coseKey'] = $coseKey;
        }

        return $result;
    }

    /**
     * @param  array<mixed>  $cose
     * @return array{0: string, 1: int}
     */
    protected function coseKeyToPem(array $cose): array
    {
        $kty = (int) ($cose[1] ?? 0);
        $alg = (int) ($cose[3] ?? 0);

        if ($kty === 2) {
            // EC2 key (must be P-256 / crv = 1 for ES256)
            $crv = (int) ($cose[-1] ?? 0);
            $x = $cose[-2] ?? null;
            $y = $cose[-3] ?? null;
            if ($crv !== 1 || ! is_string($x) || ! is_string($y)) {
                throw new RuntimeException('Only P-256 (ES256) EC passkeys are supported for EC credentials.');
            }
            $x = str_pad(substr($x, -32), 32, "\x00", STR_PAD_LEFT);
            $y = str_pad(substr($y, -32), 32, "\x00", STR_PAD_LEFT);
            $der = hex2bin('3059301306072a8648ce3d020106082a8648ce3d030107034200')."\x04".$x.$y;

            return [$this->derToPem($der), $alg !== 0 ? $alg : -7];
        }

        if ($kty === 3) {
            // RSA key (RS256)
            $n = $cose[-1] ?? null;
            $e = $cose[-2] ?? null;
            if (! is_string($n) || ! is_string($e)) {
                throw new RuntimeException('Invalid RSA COSE public key parameters.');
            }
            $rsaPub = $this->asn1Sequence($this->asn1Integer($n).$this->asn1Integer($e));
            $algId = hex2bin('300d06092a864886f70d0101010500');
            $bitString = "\x03".$this->asn1Length(strlen($rsaPub) + 1)."\x00".$rsaPub;
            $der = $this->asn1Sequence($algId.$bitString);

            return [$this->derToPem($der), $alg !== 0 ? $alg : -257];
        }

        throw new RuntimeException("Unsupported passkey algorithm/key type (kty={$kty}, alg={$alg}).");
    }

    protected function normalizeSignature(int $coseAlg, string $signature): string
    {
        if ($coseAlg === -7 && strlen($signature) === 64 && ord($signature[0]) !== 0x30) {
            // Convert raw IEEE P1363 r||s to ASN.1 DER if needed
            $r = substr($signature, 0, 32);
            $s = substr($signature, 32, 32);

            return $this->asn1Sequence($this->asn1Integer($r).$this->asn1Integer($s));
        }

        return $signature;
    }

    protected function derToPem(string $der): string
    {
        return "-----BEGIN PUBLIC KEY-----\n"
            .chunk_split(base64_encode($der), 64, "\n")
            ."-----END PUBLIC KEY-----\n";
    }

    protected function asn1Length(int $len): string
    {
        if ($len < 128) {
            return chr($len);
        }

        $lenBytes = ltrim(pack('N', $len), "\x00");

        return chr(0x80 | strlen($lenBytes)).$lenBytes;
    }

    protected function asn1Sequence(string $inner): string
    {
        return "\x30".$this->asn1Length(strlen($inner)).$inner;
    }

    protected function asn1Integer(string $unsignedBytes): string
    {
        $trimmed = ltrim($unsignedBytes, "\x00");
        if ($trimmed === '') {
            $trimmed = "\x00";
        } elseif (ord($trimmed[0]) >= 0x80) {
            $trimmed = "\x00".$trimmed;
        }

        return "\x02".$this->asn1Length(strlen($trimmed)).$trimmed;
    }

    /**
     * Minimal RFC 8949 CBOR decoder supporting WebAuthn attestation objects and COSE keys.
     */
    protected function decodeCbor(string $bytes, int &$offset, int $depth = 0): mixed
    {
        if ($depth > 16) {
            throw new RuntimeException('CBOR nesting depth exceeded.');
        }

        $len = strlen($bytes);
        if ($offset >= $len) {
            throw new RuntimeException('Unexpected end of CBOR payload.');
        }

        $initial = ord($bytes[$offset++]);
        $major = $initial >> 5;
        $info = $initial & 0x1F;

        if ($info === 31) {
            return match ($major) {
                2, 3 => $this->readIndefiniteString($bytes, $offset, $major),
                4 => $this->readIndefiniteArray($bytes, $offset, $depth),
                5 => $this->readIndefiniteMap($bytes, $offset, $depth),
                default => throw new RuntimeException('Unsupported indefinite CBOR major type.'),
            };
        }

        $val = $this->readCborLength($bytes, $offset, $info);

        switch ($major) {
            case 0:
                return $val;
            case 1:
                return -1 - $val;
            case 2:
            case 3:
                if ($offset + $val > $len) {
                    throw new RuntimeException('Truncated CBOR byte/text string.');
                }
                $str = substr($bytes, $offset, $val);
                $offset += $val;

                return $str;
            case 4:
                $arr = [];
                for ($i = 0; $i < $val; $i++) {
                    $arr[] = $this->decodeCbor($bytes, $offset, $depth + 1);
                }

                return $arr;
            case 5:
                $map = [];
                for ($i = 0; $i < $val; $i++) {
                    $k = $this->decodeCbor($bytes, $offset, $depth + 1);
                    $v = $this->decodeCbor($bytes, $offset, $depth + 1);
                    if (! is_int($k) && ! is_string($k)) {
                        throw new RuntimeException('Invalid CBOR map key.');
                    }
                    $map[$k] = $v;
                }

                return $map;
            case 6:
                return $this->decodeCbor($bytes, $offset, $depth + 1);
            case 7:
                return match ($info) {
                    20 => false,
                    21 => true,
                    22, 23 => null,
                    default => $val,
                };
        }

        throw new RuntimeException('Unsupported CBOR type.');
    }

    protected function readCborLength(string $bytes, int &$offset, int $info): int
    {
        if ($info < 24) {
            return $info;
        }

        $len = strlen($bytes);
        if ($info === 24) {
            if ($offset + 1 > $len) {
                throw new RuntimeException('Truncated CBOR uint8.');
            }

            return ord($bytes[$offset++]);
        }
        if ($info === 25) {
            if ($offset + 2 > $len) {
                throw new RuntimeException('Truncated CBOR uint16.');
            }
            $v = unpack('n', substr($bytes, $offset, 2))[1];
            $offset += 2;

            return $v;
        }
        if ($info === 26) {
            if ($offset + 4 > $len) {
                throw new RuntimeException('Truncated CBOR uint32.');
            }
            $v = unpack('N', substr($bytes, $offset, 4))[1];
            $offset += 4;

            return $v;
        }
        if ($info === 27) {
            if ($offset + 8 > $len) {
                throw new RuntimeException('Truncated CBOR uint64.');
            }
            $parts = unpack('Nhi/Nlo', substr($bytes, $offset, 8));
            $offset += 8;

            return ($parts['hi'] << 32) | $parts['lo'];
        }

        throw new RuntimeException("Unsupported CBOR additional info: {$info}");
    }

    protected function readIndefiniteString(string $bytes, int &$offset, int $major): string
    {
        $out = '';
        $len = strlen($bytes);
        while ($offset < $len) {
            if (ord($bytes[$offset]) === 0xFF) {
                $offset++;

                return $out;
            }
            $chunk = $this->decodeCbor($bytes, $offset);
            if (! is_string($chunk)) {
                throw new RuntimeException('Invalid chunk inside indefinite CBOR string.');
            }
            $out .= $chunk;
        }
        throw new RuntimeException('Unterminated indefinite CBOR string.');
    }

    /**
     * @return array<int, mixed>
     */
    protected function readIndefiniteArray(string $bytes, int &$offset, int $depth): array
    {
        $arr = [];
        $len = strlen($bytes);
        while ($offset < $len) {
            if (ord($bytes[$offset]) === 0xFF) {
                $offset++;

                return $arr;
            }
            $arr[] = $this->decodeCbor($bytes, $offset, $depth + 1);
        }
        throw new RuntimeException('Unterminated indefinite CBOR array.');
    }

    /**
     * @return array<int|string, mixed>
     */
    protected function readIndefiniteMap(string $bytes, int &$offset, int $depth): array
    {
        $map = [];
        $len = strlen($bytes);
        while ($offset < $len) {
            if (ord($bytes[$offset]) === 0xFF) {
                $offset++;

                return $map;
            }
            $k = $this->decodeCbor($bytes, $offset, $depth + 1);
            $v = $this->decodeCbor($bytes, $offset, $depth + 1);
            if (! is_int($k) && ! is_string($k)) {
                throw new RuntimeException('Invalid key in indefinite CBOR map.');
            }
            $map[$k] = $v;
        }
        throw new RuntimeException('Unterminated indefinite CBOR map.');
    }

    protected function originMatches(string $expectedOrigin, string $actualOrigin): bool
    {
        if (hash_equals(rtrim($expectedOrigin, '/'), rtrim($actualOrigin, '/'))) {
            return true;
        }

        $exp = parse_url($expectedOrigin);
        $act = parse_url($actualOrigin);
        if (! is_array($exp) || ! is_array($act)) {
            return false;
        }

        return ($exp['scheme'] ?? '') === ($act['scheme'] ?? '')
            && ($exp['host'] ?? '') === ($act['host'] ?? '')
            && ($exp['port'] ?? null) === ($act['port'] ?? null);
    }

    protected function defaultDeviceName(?string $ua): string
    {
        $agent = (string) $ua;
        if (str_contains($agent, 'iPhone')) {
            return 'iPhone Passkey';
        }
        if (str_contains($agent, 'iPad')) {
            return 'iPad Passkey';
        }
        if (str_contains($agent, 'Macintosh') || str_contains($agent, 'Mac OS')) {
            return 'Mac Touch ID Passkey';
        }
        if (str_contains($agent, 'Android')) {
            return 'Android Device Passkey';
        }
        if (str_contains($agent, 'Windows')) {
            return 'Windows Hello Passkey';
        }

        return 'Security Key / Passkey';
    }

    public function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    public function base64UrlDecode(string $data): string
    {
        $clean = strtr(trim($data), '-_', '+/');
        $pad = strlen($clean) % 4;
        if ($pad > 0) {
            $clean .= str_repeat('=', 4 - $pad);
        }
        $decoded = base64_decode($clean, true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64url encoding in passkey payload.');
        }

        return $decoded;
    }
}
