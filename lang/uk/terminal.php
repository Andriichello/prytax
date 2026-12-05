<?php

/*
 * Тексти термінала (`prytax:terminal`, `prytax:declaration`) українською: заголовки, стовпці, статуси кварталів,
 * декларація і повідомлення про помилки, які кажуть, що робити.
 */
return [
    'date_format' => 'd.m.Y',
    'dash' => '—',
    'closed' => 'закритий',
    'choose_user' => 'Від імені якого користувача читати?',
    'group' => 'ФОП :group група',
    'loaded_at' => 'дані на :time',
    'quarter' => ':roman кв.',
    'quarter_of_year' => ':roman кв. :year',

    'columns' => [
        'period' => 'Період',
        'income' => 'Дохід, грн',
        'single_tax' => 'ЄП',
        'military_levy' => 'ВЗ',
        'social_contribution' => 'ЄСВ',
        'status' => 'Статус',
    ],

    'cap' => 'ліміт :percent %',

    'status' => [
        'in_progress' => 'триває',
        'overdue' => 'прострочено з :date',
        'due' => 'сплатити до :date',
        'paid' => 'сплачено',
        'none' => '—',
    ],

    'declaration' => [
        'title' => 'Декларація за :quarter',
        'annual' => 'річна',
        'status' => [
            'none' => 'не подана',
            'filled' => 'заповнена',
            'submitted' => 'подана',
            'rejected' => 'відхилена',
            'accepted' => 'прийнята',
            'corrected' => 'уточнена',
        ],
        'columns' => [
            'row' => '',
            'ytd' => 'З початку року',
            'previous' => 'Попередньо задекларовано',
            'quarter' => 'За квартал',
        ],
        'income' => 'Дохід',
        'single_tax' => 'ЄП :rate %',
        'military_levy' => 'ВЗ :rate %',
        'esv' => 'ЄСВ: :quarter за квартал (:months міс. × :monthly), :ytd з початку року',
        'cap' => 'Ліміт доходу: :ytd з :cap (:percent %)',
        'excess' => 'перевищення :excess, податок :tax',
        'to_pay' => 'Залишилось сплатити: :total',
        'to_pay_each' => 'ЄП :single_tax · ВЗ :military_levy · ЄСВ :social_contribution',
        'due' => 'Строки: декларація до :declaration, ЄП і ВЗ до :taxes, ЄСВ до :esv',
        'state' => 'Статус: :status',
        'received' => 'Отримано: :amounts',
        'not_tracked' => 'Податки цього кварталу не ведуться в PryTax.',
    ],

    'errors' => [
        'no_users' => 'У PryTax ще немає користувача, який може увійти.',
        'name_user' => 'Укажіть користувача: --user=<e-mail>. Користувачі: :users.',
        'no_user' => 'Немає користувача :email. Користувачі: :users.',
        'suspended' => 'Користувач :email не може увійти: його призупинено.',
        'no_locale' => 'Немає мови «:locale»: є :locales.',
        'forbidden' => 'Роль користувача :user цього не дозволяє.',
        'no_profiles' => 'Тут ще немає ФОП.',
        'name_profile' => 'Укажіть ФОП: --profile=<id або частина імені>. ФОП: :profiles.',
        'no_profile_id' => 'Немає ФОП #:id. ФОП: :profiles.',
        'no_profile_name' => 'Жоден ФОП не зветься «:name». ФОП: :profiles.',
        'several_profiles' => '«:name» — це кілька ФОП: :profiles.',
        'period' => 'Період «:period» — не квартал: укажіть його як 2026Q3.',
        'theme' => 'Теми «:theme» немає: є auto, light, dark.',
    ],
];
