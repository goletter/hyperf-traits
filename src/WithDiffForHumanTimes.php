<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */
namespace Goletter\Traits;

use Carbon\Carbon;
use Hyperf\Stringable\Str;

trait WithDiffForHumanTimes
{
    public function __call($method, $arguments)
    {
        if (Str::endsWith($method, 'TimeagoAttribute')) {
            $date = $this->{Str::snake(substr($method, 3, -16))};

            if ($date instanceof Carbon) {
                Carbon::setLocale('zh');
                $now = Carbon::now();

                if ($date->diffInDays($now) <= 15) {
                    return $date->diffForHumans();
                }

                return $date->year == $now->year ? $date->format('m-d') : $date->format('Y-m-d');
            }

            return $date;
        }

        return parent::__call($method, $arguments);
    }
}
