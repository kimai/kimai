<?php

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Validator\Constraints;

use Symfony\Component\Validator\Constraints\Regex;

final class Duration extends Regex
{
    /**
     * Negative durations are not allowed by default, but can be activated (e.g. for plugins).
     */
    public bool $allowNegative = false;

    /**
     * @param array<string, mixed>|null $options
     */
    public function __construct(?array $options = null)
    {
        $options ??= [];
        $allowNegative = (bool) ($options['allowNegative'] ?? false);
        unset($options['allowNegative']);

        $negative = $allowNegative ? '-?' : '';

        $patterns = [
            // decimal times (can be separated by comma or dot, depending on the locale)
            $negative . '[0-9]{1,}',
            $negative . '[0-9]{1,}[,.]{1}[0-9]{1,}',
            // ISO style time spans like 01:37
            $negative . '[0-9]{1,}:[0-9]{1,}:[0-9]{1,}',
            $negative . '[0-9]{1,}:[0-9]{1,}',
            // https://en.wikipedia.org/wiki/ISO_8601#Time_intervals
            '[0-9]{1,}[hHmMsS]{1}',
            '[0-9]{1,}[hH]{1}[0-9]{1,}[mM]{1}',
            '[0-9]{1,}[hHmM]{1}[0-9]{1,}[sS]{1}',
            '[0-9]{1,}[mM]{1}[0-9]{1,}[sS]{1}',
            '[0-9]{1,}[hH]{1}[0-9]{1,}[mM]{1}[0-9]{1,}[sS]{1}',
        ];
        $options['pattern'] = '/^' . implode('$|^', $patterns) . '$/';

        parent::__construct($options);

        $this->allowNegative = $allowNegative;
    }
}
