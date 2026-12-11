# ThinkPHP Page oracle (test-only)

Upstream: https://github.com/top-think/thinkphp/blob/260256dd469e37b186b09d1ce3c7c698b9ac6790/ThinkPHP/Library/Think/Page.class.php

Retrieved by read-only GET from the official ThinkPHP 3.2 branch, pinned commit `260256dd469e37b186b09d1ce3c7c698b9ac6790`.
File SHA256: `ed2e6830f3e9f8a41a418472e0cc79b0a157f6b95752c469e6fda34a4dbebb78`.
Original copyright/license header retained, Apache-2.0 license copied alongside. No framework installation or production dependency.

The oracle executes the unchanged source, with only `Think\C` and `Think\U` stubbed for URL/config isolation. `rollPage=10`, the owner-provided theme and visible navigation labels are explicitly configured; `lastSuffix=false` preserves the supplied `»` label rather than the framework's default last-page-number suffix. Tests compare actual upstream output with the V2 window across first/middle/tail/boundary/out-of-range/one-page/zero-row cases.

This verifies the official class's rules, not a claim that the legacy server's class-file hash was inspected.
