<?php
namespace App\Services\Ppb\Line;

/** Distinguish empty parsed content without changing other callers' validation message/status. */
class EmptyLongText extends \Illuminate\Validation\ValidationException {}
