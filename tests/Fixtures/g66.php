<?php

// G66, Expert 30965. Input order and both identical gpt-5.4 responses supplied by the operator.
$game = [
    'matchup' => '義大利超級盃 拉齊歐@國際米蘭',
    'away' => '拉齊歐',
    'home' => '國際米蘭',
    'play_type' => 1,
    'play_value' => '1:0',
    'market_type' => 2,
];
// Only the five standard picks participate. No names, accounts or BONUS.
$inputs = [
    '推 讓分1：0，和局',
    '推 讓分1：0 拉齊歐',
    '推 讓分1：0 國際米蘭1：0',
    '推 讓分1:0，和局1:0',
    '推 讓分1:0，國際米蘭1:0',
];

$response = [
    'analyst1' => ['recommend' => '和局', 'recommend_pick' => '推 讓分 和局1:0'],
    'analyst2' => ['recommend' => '客隊', 'recommend_pick' => '推 讓分 拉齊歐1:0'],
    'analyst3' => ['recommend' => '主隊', 'recommend_pick' => '推 讓分 國際米蘭1:0'],
    'analyst4' => ['recommend' => '和局', 'recommend_pick' => '推 讓分 和局1:0'],
    'analyst5' => ['recommend' => '主隊', 'recommend_pick' => '推 讓分 國際米蘭1:0'],
    'majority' => '推 讓分 國際米蘭1:0',
];

return [$game, $inputs, $response];
