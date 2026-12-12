<?php
namespace App\Services\Ppb\LegacySnapshot;
final class SnapshotAttendanceConflict extends \RuntimeException { public function __construct(public array $counts){parent::__construct('V2_ATTENDANCE_DUPLICATES');} }
