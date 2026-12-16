<?php

declare(strict_types=1);

namespace EnrolmentSync\Cli;

enum Format: string
{
    case Text = 'text';
    case Json = 'json';
}
