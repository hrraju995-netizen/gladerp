<?php

namespace App;

use App\Models\AccountState;
use App\Models\User;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Connection;
use RuntimeException;
use Throwable;

final class ConsumeRecoveryCode
{
    public function __construct(private Connection $connection, private Encrypter $encrypter) {}

    public function consume(User $user, #[\SensitiveParameter] string $code): void
    {
        try {
            $name = $this->connection->getName();
            if (! is_string($name) || $name === '' || $user->getConnectionName() !== $name
                || preg_match('/\A[1-9][0-9]*\z/', (string) $user->getKey()) !== 1
                || $this->connection->transactionLevel() !== 0 || $code === '' || strlen($code) > 256) {
                throw new RuntimeException('Recovery unavailable.');
            }

            $ciphertext = $this->connection->transaction(function () use ($user, $code): string {
                $row = $this->connection->table('users')->where('id', $user->getKey())->lockForUpdate()->first();
                if ($row === null || (string) ($row->id ?? '') !== (string) $user->getKey()
                    || ! AccountState::permitsAuthenticationForStoredValue($row->account_state ?? null)) {
                    throw new RuntimeException('Recovery denied.');
                }
                if (! AccountAccessVersion::valid($row->account_access_version ?? null)
                    || $row->account_access_version !== ($user->getAttributes()['account_access_version'] ?? null)) {
                    throw new RuntimeException('Recovery state changed.');
                }
                foreach (['password', 'two_factor_secret', 'two_factor_confirmed_at'] as $field) {
                    if (! is_string($row->{$field} ?? null) || $row->{$field} === ''
                        || $row->{$field} !== ($user->getAttributes()[$field] ?? null)) {
                        throw new RuntimeException('Recovery state changed.');
                    }
                }

                if (! is_string($row->two_factor_recovery_codes ?? null)) {
                    throw new RuntimeException('Recovery unavailable.');
                }
                $codes = json_decode($this->encrypter->decrypt($row->two_factor_recovery_codes), true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($codes) || ! array_is_list($codes)) {
                    throw new RuntimeException('Recovery unavailable.');
                }
                $remaining = [];
                $matched = 0;
                foreach ($codes as $stored) {
                    if (! is_string($stored) || $stored === '') {
                        throw new RuntimeException('Recovery unavailable.');
                    }
                    if (hash_equals($stored, $code)) {
                        $matched++;
                    } else {
                        $remaining[] = $stored;
                    }
                }
                if ($matched !== 1) {
                    throw new RuntimeException('Recovery code unavailable.');
                }
                $encrypted = $this->encrypter->encrypt(json_encode($remaining, JSON_THROW_ON_ERROR));
                $changed = $this->connection->table('users')->where('id', $user->getKey())
                    ->where('two_factor_recovery_codes', $row->two_factor_recovery_codes)
                    ->update(['two_factor_recovery_codes' => $encrypted]);
                if ($changed !== 1) {
                    throw new RuntimeException('Recovery code was not consumed.');
                }

                return $encrypted;
            }, 1);

            $user->setRawAttributes(array_replace($user->getAttributes(), ['two_factor_recovery_codes' => $ciphertext]));
        } catch (Throwable) {
            throw new RuntimeException('Recovery verification could not be completed.');
        }
    }
}
