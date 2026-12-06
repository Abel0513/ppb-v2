<?php
namespace App\Services\Ppb\Line;

/** Messages are fixed public reason codes, never HTTP/SQL/token payloads. */
final class LineAuthException extends \RuntimeException {}
