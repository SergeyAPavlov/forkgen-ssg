<?php

declare(strict_types=1);

use ForkGen\Hook\FieldText;
use ForkGen\Log\Logger;

// The "field_text" hook of the fixture: replaces "{{year}}" in every text field and data file.
return static function (FieldText $field, Logger $logger): string {
    return str_replace('{{year}}', '2026', $field->text);
};
