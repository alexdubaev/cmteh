<?php

declare(strict_types=1);

namespace Cmteh;

use InvalidArgumentException;
use stdClass;

/** Consent to personal data processing (152-FZ) shared by lead and quote submissions. */
final class Privacy
{
    /** Revision of the published /privacy text; raise together with opencart/content/privacy.ndjson. */
    public const VERSION = '2026-12-11';
    public const CONSENT_ERROR = 'consent_required';
    public const CONSENT_MESSAGE = 'Подтвердите согласие на обработку персональных данных, чтобы отправить форму.';

    /** Returns the accepted policy version or rejects a submission without explicit consent. */
    public static function requireConsent(stdClass $body): string
    {
        $value = $body->consent ?? null;
        if ($value === true || $value === 1 || $value === '1') {
            return self::VERSION;
        }
        throw new ConsentRequired(self::CONSENT_MESSAGE);
    }

    /** @return array{status: int, body: array{error: string, message: string}} */
    public static function rejection(): array
    {
        return ['status' => 422, 'body' => ['error' => self::CONSENT_ERROR, 'message' => self::CONSENT_MESSAGE]];
    }
}

final class ConsentRequired extends InvalidArgumentException
{
}
