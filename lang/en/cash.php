<?php

// Cash (December 26 task): who has it, what a technician has in hand and the settlement with the company.
return [
    'received' => 'Cash received',
    'holder' => 'Who has the cash',
    'owner' => 'Owner',
    'received_hint' => ':amount stays unpaid on the invoice.',
    'on_job' => 'Cash: :amount',
    'no_holder' => 'Choose who has it',
    'edit' => 'Edit cash',
    'locked' => 'This cash is already handed over or settled. Ask the Owner to change it.',
    'wrong_holder' => 'Choose a technician of this job or the Owner.',
    'more_than_has' => 'There is only :amount in hand.',
    'already_reversed' => 'This entry was already reversed.',
    'payment_voided' => 'Cash payment voided',
    'payment_changed' => 'Cash payment changed',
    'cash_disabled' => 'This company does not take cash (Company settings).',

    'settlement' => [
        'their_share' => "Technician's share",
        'my_share' => 'My share',
        'in_hand' => 'Cash in hand',
        'empty' => 'No cash in hand.',
        'other' => 'Earlier settlement',
        'owner' => [
            'to_technician' => 'You owe :name :amount',
            'to_company' => ':name owes you :amount',
        ],
        'mine' => [
            'to_technician' => 'You will receive :amount',
            'to_company' => 'You owe the company :amount',
        ],
        'settled' => 'All settled',
    ],

    'handed_over' => [
        'action' => 'Cash handed over',
        'list' => 'Cash handed over',
        'amount' => 'Amount',
        'date' => 'Date',
        'note' => 'Note',
        'undo' => 'Undo',
        'undo_title' => 'Undo :amount handed over?',
        'undo_text' => 'The cash goes back to what :name has in hand.',
        'saved' => 'Cash handed over saved.',
        'undone' => 'Entry undone.',
    ],

    'payout' => [
        'share' => 'Share for the ticked jobs',
        'deduct' => 'Deduct cash in hand',
        'minus' => 'Minus cash',
        'back' => 'Cash returned to the technician',
        'transfer' => 'To transfer',
        'left' => ':amount of cash stays for the next payout.',
        'history_share' => 'Share',
        'history_cash' => 'Taken off in cash',
        'history_transfer' => 'Transferred',
    ],
];
