<?php

declare(strict_types=1);

/**
 * Sign-in at EMS-ESP for the fault code packs.
 *
 * EMS-ESP gives out its fault code packs (/rest/faultPacks, /rest/faultPack) only to signed-in users – any user,
 * no admin rights needed – and does not take the API key there. With a user entered in the gateway the module
 * signs in like the web interface (/rest/signIn) and keeps the token in memory (sign-ins of EMS-ESP last 30 days).
 * Without a user it tries the API key, so the explanations also work if EMS-ESP accepts it there one day.
 * The password is only sent to EMS-ESP – never shown, never in the debug.
 */
trait EMSESPLogin
{
    /** A token is used at most this long before the module signs in again (EMS-ESP: 30 days). */
    private static int $tokenMaxAge = 20 * 86400;

    /** GET on the web interface (/rest/…) with the sign-in, or with the API key if no user is entered. */
    private function RestGet(string $path): array
    {
        $host = $this->Host();
        if ($host === '') {
            return [0, ''];
        }
        $user = trim($this->ReadPropertyString('FaultUser'));
        if ($user === '') {
            $key = trim($this->ReadPropertyString('ApiKey'));
            return $key === '' ? [0, ''] : $this->HttpGet('http://' . $host . $path, $key);
        }
        $token = $this->RestToken(false);
        if ($token === null) {
            return [(int) ($this->ReadJson('SignIn')['code'] ?? 401), ''];
        }
        $result = $this->HttpGet('http://' . $host . $path, $token);
        if ($result[0] === 401) {
            // Token expired or EMS-ESP restarted with a new secret: sign in once more
            $token = $this->RestToken(true);
            $result = $token === null ? [(int) ($this->ReadJson('SignIn')['code'] ?? 401), ''] : $this->HttpGet('http://' . $host . $path, $token);
        }
        return $result;
    }

    /** Token of the user entered in the gateway (kept in memory); null if the sign-in fails. */
    private function RestToken(bool $renew): ?string
    {
        $user = trim($this->ReadPropertyString('FaultUser'));
        $password = $this->ReadPropertyString('FaultPassword');
        $hash = md5($user . "\n" . $password);
        $kept = json_decode($this->GetBuffer('RestToken'), true);
        if (!$renew && is_array($kept) && ($kept['hash'] ?? '') === $hash && time() - (int) ($kept['time'] ?? 0) < self::$tokenMaxAge) {
            return (string) $kept['token'];
        }
        [$code, $token] = $this->SignIn($this->Host(), $user, $password);
        $this->WriteAttributeString('SignIn', json_encode(['user' => $user, 'code' => $code, 'time' => time()], self::JSON_FLAGS));
        $this->SetBuffer('RestToken', $token === null ? '' : json_encode(['hash' => $hash, 'token' => $token, 'time' => time()]));
        return $token;
    }

    /** Signs in at EMS-ESP: [HTTP code, token or null]. */
    private function SignIn(string $host, string $user, string $password): array
    {
        if ($host === '' || $user === '') {
            return [0, null];
        }
        [$code, $body] = $this->HttpPost('http://' . $host . '/rest/signIn', json_encode(['username' => $user, 'password' => $password]));
        $data = json_decode($body, true);
        $token = is_array($data) ? ($data['access_token'] ?? $data['accessToken'] ?? $data['token'] ?? null) : null;
        if ($code !== 200 || !is_string($token) || $token === '') {
            $this->SendDebug('Sign-in', sprintf('as "%s" refused (HTTP %d)', $user, $code), 0);
            return [$code === 200 ? 0 : $code, null];
        }
        $this->SendDebug('Sign-in', sprintf('as "%s" ok', $user), 0);
        return [200, $token];
    }

    /** User or password changed: forget the token, read the packs again at the next check. */
    private function CheckSignInChange(): void
    {
        $signature = md5(trim($this->ReadPropertyString('FaultUser')) . "\n" . $this->ReadPropertyString('FaultPassword'));
        if ($this->ReadAttributeString('SignInSignature') === $signature) {
            return;
        }
        $this->WriteAttributeString('SignInSignature', $signature);
        $this->WriteAttributeString('SignIn', '{}');
        $this->SetBuffer('RestToken', '');
        $packs = $this->ReadJson('FaultPacks');
        $packs['time'] = 0; // Watch reads the list again right away
        $this->WriteAttributeString('FaultPacks', json_encode($packs, self::JSON_FLAGS));
    }

    /** Button "Check sign-in" in the popup: signs in with the typed values and reads the list of packs. */
    private function SignInTest(string $fields): void
    {
        $values = json_decode($fields, true);
        $user = trim((string) ($values[0] ?? ''));
        $password = (string) ($values[1] ?? '');
        $host = $this->Host();
        if ($user === '' || $password === '') {
            $text = $this->Translate('Please enter user and password.');
        } elseif ($host === '') {
            $text = $this->Translate('The address of EMS-ESP is not known yet (section "Connection").');
        } else {
            [$code, $token] = $this->SignIn($host, $user, $password);
            if ($token === null) {
                $text = $this->SignInErrorText($code);
            } else {
                [$listCode, $body] = $this->HttpGet('http://' . $host . '/rest/faultPacks', $token);
                if ($listCode !== 200) {
                    $text = sprintf($this->Translate('Signed in, but EMS-ESP does not give out the list of fault code packs (HTTP %d).'), $listCode);
                } else {
                    $packs = EMSESPFaults::PackList(json_decode($body, true));
                    $text = $packs === []
                        ? $this->Translate('Signed in · no fault code pack installed yet (EMS-ESP → Download/Upload).')
                        : sprintf($this->Translate('Signed in · %d pack(s) found: %s.'), count($packs), $this->PackNames($packs));
                }
            }
        }
        $this->UpdateFormField('SignInResult', 'caption', $text);
    }

    private function SignInErrorText(int $code): string
    {
        switch ($code) {
            case 0:
                return sprintf($this->Translate('EMS-ESP does not answer at %s.'), $this->Host());
            case 401:
            case 403:
                return $this->Translate('Sign-in refused – user or password wrong.');
            case 428:
                return $this->Translate('EMS-ESP first wants a new password – sign in once in its web interface.');
        }
        return sprintf($this->Translate('Sign-in failed (HTTP %d).'), $code);
    }

    private function PackNames(array $packs): string
    {
        return implode(', ', array_map(function (array $pack): string {
            return $pack['brand'] . ' (' . $pack['lang'] . ($pack['version'] !== '' ? ', ' . sprintf($this->Translate('as of %s'), $pack['version']) : '') . ')';
        }, $packs));
    }

    /** Line in the section "Explanations of the fault codes". */
    private function FaultPackInfo(): string
    {
        $state = $this->ReadJson('FaultPacks');
        $user = trim($this->ReadPropertyString('FaultUser'));
        $signIn = $this->ReadJson('SignIn');
        if ($user !== '' && isset($signIn['code']) && $signIn['code'] !== 200) {
            return sprintf($this->Translate('Sign-in as "%s" did not work: %s'), $user, $this->SignInErrorText((int) $signIn['code']));
        }
        if (!isset($state['code'])) {
            return $user === '' ? $this->Translate('Not set up yet – EMS-ESP gives out its fault code packs only after a sign-in.') : $this->Translate('Not checked yet.');
        }
        if (in_array($state['code'], [401, 403], true) && $user === '') {
            return $this->Translate('Not set up yet – EMS-ESP gives out its fault code packs only after a sign-in.');
        }
        if ($state['code'] !== 200 && ($state['packs'] ?? []) === []) {
            return sprintf($this->Translate('The list of fault code packs could not be read (HTTP %d).'), $state['code']);
        }
        $prefix = $user !== '' ? sprintf($this->Translate('Signed in as "%s"'), $user) . ' · ' : '';
        if (($state['packs'] ?? []) === []) {
            return $prefix . $this->Translate('no fault code pack installed (EMS-ESP → Download/Upload).');
        }
        return $prefix . sprintf($this->Translate('pack %s.'), $this->PackNames($state['packs']));
    }
}
