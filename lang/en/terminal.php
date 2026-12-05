<?php

/*
 * Texts of the terminal (`prytax:terminal`, `prytax:declaration`) in English: the headers, the columns, the quarters'
 * statuses, the declaration and the errors, which say what to do. ФОП, ЄП, ВЗ and ЄСВ stay as they are.
 */
return [
    'date_format' => 'Y-m-d',
    'dash' => '—',
    'closed' => 'closed',
    'choose_user' => 'Read PryTax as which user?',
    'group' => 'ФОП, group :group',
    'loaded_at' => 'as of :time',
    'quarter' => 'Q:number',
    'quarter_of_year' => 'Q:number :year',

    'columns' => [
        'period' => 'Period',
        'income' => 'Income, UAH',
        'single_tax' => 'ЄП',
        'military_levy' => 'ВЗ',
        'social_contribution' => 'ЄСВ',
        'status' => 'Status',
    ],

    'cap' => 'cap :percent%',

    'status' => [
        'in_progress' => 'in progress',
        'overdue' => 'overdue since :date',
        'due' => 'due :date',
        'paid' => 'paid',
        'none' => '—',
    ],

    'declaration' => [
        'title' => 'Declaration for :quarter',
        'annual' => 'annual',
        'status' => [
            'none' => 'not filed',
            'filled' => 'filled in',
            'submitted' => 'submitted',
            'rejected' => 'rejected',
            'accepted' => 'accepted',
            'corrected' => 'corrected',
        ],
        'columns' => [
            'row' => '',
            'ytd' => 'Since 1 January',
            'previous' => 'Previously declared',
            'quarter' => 'This quarter',
        ],
        'income' => 'Income',
        'single_tax' => 'ЄП :rate%',
        'military_levy' => 'ВЗ :rate%',
        'esv' => 'ЄСВ: :quarter this quarter (:months mo. × :monthly), :ytd since 1 January',
        'cap' => 'Income cap: :ytd of :cap (:percent%)',
        'excess' => 'excess :excess, tax :tax',
        'to_pay' => 'Left to pay: :total',
        'to_pay_each' => 'ЄП :single_tax · ВЗ :military_levy · ЄСВ :social_contribution',
        'due' => 'Due: declaration by :declaration, ЄП and ВЗ by :taxes, ЄСВ by :esv',
        'state' => 'Status: :status',
        'received' => 'Received: :amounts',
        'not_tracked' => 'PryTax doesn\'t track this quarter\'s taxes.',
    ],

    'errors' => [
        'no_users' => 'PryTax has no user who can sign in yet.',
        'name_user' => 'Name the user: --user=<e-mail>. Users: :users.',
        'no_user' => 'There\'s no user :email. Users: :users.',
        'suspended' => 'The user :email can\'t sign in: they are suspended.',
        'no_locale' => 'There\'s no language ":locale": there are :locales.',
        'forbidden' => 'The role of :user doesn\'t allow this.',
        'no_profiles' => 'There\'s no ФОП here yet.',
        'name_profile' => 'Name the ФОП: --profile=<id or part of the name>. ФОП: :profiles.',
        'no_profile_id' => 'There\'s no ФОП #:id. ФОП: :profiles.',
        'no_profile_name' => 'No ФОП is named ":name". ФОП: :profiles.',
        'several_profiles' => 'Several ФОП match ":name": :profiles.',
        'period' => 'The period ":period" isn\'t a quarter: give it as 2026Q3.',
        'theme' => 'There\'s no theme ":theme": there are auto, light, dark.',
    ],
];
