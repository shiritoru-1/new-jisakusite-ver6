<?php
// しりとる アクセスカウンター 設定
// ここを書き換えるだけで挙動を変えられます。
return [
    // 外部カウンター（f-counter）から引き継ぐ開始数。
    // 初回アクセス時にこの数から数え始めます。切り替え直前に現在数へ合わせてください。
    'initial_count' => 947,

    // カウント方式: 'interval' = 同じ訪問者は interval_seconds 以内は数えない
    //               'daily' = 同じ訪問者は1日1回だけ / 'every' = リロードのたび
    'count_mode' => 'interval',
    'interval_seconds' => 30,

    // キリ番とみなす間隔（100なら100,200,300...）。ゾロ目（999など）はキリ番にしない。
    'milestone_step' => 100,

    // 「ここまでの道のり」に最初から入れておく過去の記録（日付不明は null）
    'seed_milestones' => [
        ['count' => 100, 'date' => '2026-08-15'],
        ['count' => 200, 'date' => '2026-08-29'],
        ['count' => 300, 'date' => '2026-09-05'],
        ['count' => 400, 'date' => '2026-09-16'],
        ['count' => 500, 'date' => '2026-09-29'],
        ['count' => 600, 'date' => null],
        ['count' => 700, 'date' => '2026-11-05'],
        ['count' => 800, 'date' => '2026-11-08'],
    ],

    'timezone' => 'Asia/Tokyo',
];
