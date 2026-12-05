<?php
declare(strict_types=1);

/**
 * Rate limit buckets: [limit, window in seconds].
 * window = 60 means "N requests per minute".
 */
return [
    'login'            => [10, 60],
    'register'         => [20, 3600],
    'password_reset'   => [5, 3600],
    'verification_code'=> [10, 3600],
    'signal'           => [120, 60],
    'chat'             => [60, 60],
    'media'            => [30, 300],
    'post'             => [30, 300],
    'comment'          => [60, 300],
    'reaction'         => [120, 300],
    'status'           => [30, 300],
    'report'           => [10, 3600],
    'search'           => [60, 60],
    'poll'             => [600, 60],
    'wallet'           => [30, 60],
    'payment'          => [20, 60],
    'transfer'         => [20, 3600],
    'admin'            => [300, 60],
    'api'              => [600, 60],
    'health'           => [60, 60],
];
