<?php

return [
    'from' => 'From',
    'to' => 'To',
    'pending' => 'To pay',
    'history' => 'History',
    'columns' => [
        'revenue' => 'Without taxes',
        'expenses' => 'Expenses',
        'profit' => 'Profit',
        'share' => 'Share',
    ],
    'percent' => '%',
    'no_share' => 'Set the share — not in the total',
    'total' => 'To pay out',
    'paid_out' => 'Paid out',
    'paid_out_done' => 'Payout saved.',
    'paid_on' => 'Date',
    'pay_amount' => 'Amount',
    'method' => 'Method',
    'methods' => [
        'e_transfer' => 'E-transfer',
        'cash' => 'Cash',
        'cheque' => 'Cheque',
        'bank_transfer' => 'Bank transfer',
        'other' => 'Other',
        // Covered by the technician's cash in full.
        'offset' => 'Kept in cash',
    ],
    'errors' => [
        'paid_out' => 'This job is already paid out.',
        'nothing' => 'No job with a share to pay out.',
    ],
];
