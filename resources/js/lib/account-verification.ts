import type { Account } from '@/types/accounts';
import { manufacturingPoint } from '@/lib/manufacturing-location';

export type VerificationCheck = {
    label: string;
    done: boolean;
    reason: string;
};

export function accountVerification(account: Account, photoRequired: boolean) {
    const checks: VerificationCheck[] = [
        {
            label: 'Email',
            done: Boolean(account.email_verified_at),
            reason: 'Email verification is pending.',
        },
        {
            label: 'Password',
            done: Boolean(account.password_set_at),
            reason: 'The user has not established their password.',
        },
        ...(photoRequired || account.role === 'admin'
            ? [
                  {
                      label: 'Photo',
                      done: account.has_profile_photo,
                      reason: 'A profile picture has not been uploaded.',
                  },
              ]
            : []),
        ...(account.role === 'outside_worker'
            ? [
                  {
                      label: 'Location',
                      done:
                          manufacturingPoint(
                              account.latitude,
                              account.longitude,
                          ) !== null,
                      reason: 'Valid latitude and longitude have not been saved.',
                  },
              ]
            : []),
    ];
    return {
        checks,
        verified: account.is_verified ?? checks.every((check) => check.done),
    };
}
