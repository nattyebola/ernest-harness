<?php

declare(strict_types=1);

namespace App\Context;

use Symfony\AI\Platform\Message\MessageBag;

/**
 * The user's language and timezone, carried in the conversation's metadata.
 *
 * No global state: each send carries its own preferences, which also works asynchronously (Messenger worker).
 */
final class ConversationPreferences
{
    public const string LOCALE = 'locale';
    public const string TIMEZONE = 'timezone';

    public static function apply(MessageBag $bag, string $locale, string $timezone): MessageBag
    {
        $bag->getMetadata()->add(self::LOCALE, $locale);
        $bag->getMetadata()->add(self::TIMEZONE, $timezone);

        return $bag;
    }

    public static function timezone(MessageBag $bag, string $default): string
    {
        $timezone = $bag->getMetadata()->get(self::TIMEZONE);

        return \is_string($timezone) && '' !== $timezone ? $timezone : $default;
    }
}
