import type { Messages } from '@/i18n/types';

/**
 * Ukrainian texts of the app's frame: start-up, sign-in and passwords, navigation, Ще, notifications, the quarter's
 * summary and the shared components.
 */
export default {
    /** The app's frame, when it can't start */
    startup: {
        title: 'Не вдалося відкрити PryTax',
        tryAgain: 'Спробувати знову',
    },

    /** Вхід */
    login: {
        email: 'Електронна пошта',
        password: 'Пароль',
        rememberMe: 'Запам’ятати мене',
        forgotPassword: 'Забули пароль?',
        signIn: 'Увійти',
        passwordOnlyHint: 'Введіть пароль цього PryTax.',
        accessNote: 'Доступ надає власник організації.',
        accountantNote: 'Бухгалтер бачить усі ФОП своєї практики.',
        newHere: 'Ще не працюєте в PryTax?',
        register: 'Зареєструвати організацію',
        restored: 'Застосунок відновлено з повної копії. Увійдіть обліковим записом із неї.',
    },

    /** Реєстрація організації */
    register: {
        title: 'Нова організація',
        hint: 'Створіть організацію — свій ФОП чи практику бухгалтера — і станьте її власником. Інших запросите згодом.',
        singleHint: 'Цей PryTax — лише для вас: задайте пароль. Далі збережіть набір відновлення: якщо забудете пароль, повернутися можна тільки з ним.',
        firstOwnerHint: 'Це перший запуск PryTax: створіть організацію та її власника, щоб почати роботу.',
        organization: 'Назва організації',
        name: 'Ваше ім’я',
        submit: 'Зареєструватися',
        haveAccount: 'Уже маєте обліковий запис?',
    },

    /** Забули пароль? */
    forgotPassword: {
        checkEmail: 'Перевірте пошту',
        sent:
            'Якщо {email} належить обліковому запису, ми надіслали на неї посилання для зміни пароля. Воно діє годину.',
        backToSignIn: 'Повернутися до входу',
        title: 'Зміна пароля',
        hint: 'Надішлемо посилання для нового пароля на вашу пошту.',
        recoveryTitle: 'Новий пароль',
        recoveryHint: 'Введіть код відновлення з набору відновлення (або ключ установки) і задайте новий пароль.',
        secret: 'Код відновлення або ключ',
        secretHint: 'Наприклад, K7Q2M-9XTRA-4HWPE-LD3VN',
        setPassword: 'Задати пароль і увійти',
        sendLink: 'Надіслати посилання',
        ownerRecoveryHint: 'Для власника: введіть код відновлення зі свого набору (або ключ установки) і задайте новий пароль.',
        byEmail: 'Не власник? Посилання на пошту',
        byCode: 'Маю код відновлення',
        notOwner: 'Не власник? Попросіть власника видалити вас у «Користувачах» і запросити знову.',
    },

    /** The e-mailed reset link */
    resetPassword: {
        passwordChanged: 'Пароль змінено',
        changedHint: 'Увійдіть з новим паролем. Інші сесії цього облікового запису завершено.',
        linkIncomplete: 'Посилання неповне',
        openWholeLink: 'Відкрийте посилання з листа повністю або попросіть нове.',
        sendNewLink: 'Надіслати нове посилання',
        newPassword: 'Новий пароль',
        forEmail: 'для {email}',
        confirmPassword: 'Повторіть пароль',
        savePassword: 'Зберегти пароль',
    },

    /** The e-mailed invitation */
    invitation: {
        invitationAccepted: 'Запрошення прийнято',
        acceptedHint: 'Увійдіть зі своєю поштою і щойно заданим паролем.',
        openWholeLink: 'Відкрийте посилання з листа повністю або попросіть власника організації запросити вас знову.',
        title: 'Вас запрошено',
        hint: 'Задайте пароль, щоб приєднатися до організації.',
        join: 'Приєднатися',
        acceptedHereHint: 'Тепер ця людина входить зі своєю поштою і щойно заданим паролем. Зараз у PryTax працюєте ви.',
        backToApp: 'Повернутися до PryTax',
    },

    /** Restoring the desktop app on a new computer */
    restore: {
        link: 'Відновити з копії іншого комп’ютера',
        fullLink: 'Відновити з повної копії застосунку',
        title: 'Відновлення',
        explained:
            'Оберіть набір відновлення і файл бази даних зі старого комп’ютера (його шлях указано в наборі; копіюйте його, коли PryTax закрито). Ключ набору має відкривати базу: інакше нічого не зміниться.',
        chooseKit: 'Обрати набір відновлення…',
        chooseDatabase: 'Обрати файл бази даних…',
        restore: 'Відновити',
        relaunching: 'Відновлено. PryTax перезапускається…',
        backToRegister: 'Повернутися до реєстрації',
    },

    /** The desktop app's recovery kit */
    recoveryKit: {
        title: 'Набір відновлення',
        explained:
            'Ключ цієї установки розшифровує податкові номери, IBAN і реквізити. Без нього копію бази на іншому комп’ютері не відкрити. Збережіть набір поза цим комп’ютером — у менеджері паролів або роздрукованим, — перш ніж почати.',
        explainedSingle:
            'Набір відновлення — єдиний спосіб повернутися, якщо забудете пароль: його код відновлення (або ключ) задає новий пароль у «Забули пароль?». Збережіть його поза цим комп’ютером — у менеджері паролів або роздрукованим, — перш ніж почати.',
        saveToFile: 'Завантажити файл…',
        copy: 'Скопіювати',
        copied: 'Скопійовано',
        storedSafely: 'Набір відновлення збережено в надійному місці поза цим комп’ютером',
        continue: 'Продовжити',
        confirm: 'Підтвердити',
        savedTo: 'Збережено: {path}',
        keptOn: 'Збережено {date} о {time}.',
    },

    /** A password set by someone else */
    changePassword: {
        title: 'Задайте свій пароль',
        explained: 'Пароль для {email} задав не ви, тож перед роботою його треба змінити.',
        currentPassword: 'Поточний пароль',
        confirmNewPassword: 'Повторіть новий пароль',
        change: 'Змінити пароль',
        hint: 'На інших пристроях і в інших браузерах потрібно буде увійти знову.',
        changed: 'Пароль змінено. На інших пристроях увійдіть з новим.',
    },

    /** No ФОП yet, and a page that doesn't exist */
    noProfile: {
        noFopsYet: 'Ще немає жодного ФОП',
        explained: 'Власник організації має додати ФОП, перш ніж {name} зможете працювати з обліком.',
        you: 'ви',
        pageNotFound: 'Сторінку не знайдено',
        notFoundHint: 'Можливо, посилання застаріло або в ньому помилка.',
        goHome: 'На головну',
    },

    /** The tab bar and the headers */
    nav: {
        home: 'Головна',
        invoices: 'Інвойси',
        accounting: 'Облік',
        taxes: 'Податки',
        mainNavigation: 'Основна навігація',
        back: 'Назад',
        fopGroup: 'ФОП · {group} група',
        notificationsUnread: 'Сповіщення, непрочитаних: {count}',
        books: 'Книги обліку',
        barActions: 'Книги обліку й сповіщення',
        booksShort: 'Книги',
        settings: 'Налаштування',
        management: 'Керування',
        profileDetails: 'Профіль і реквізити',
        sidebar: 'Бічне меню',
        openMenu: 'Відкрити меню',
        recordPanel: 'Запис',
    },

    /** ФОП організації: switching the ФОП, and Ще's «ФОП» card */
    profiles: {
        title: 'ФОП організації',
        fop: 'ФОП',
        change: 'Змінити ФОП',
        inOrganization: '{count} в організації',
        search: 'Пошук за ПІБ або РНОКПП',
        searchLabel: 'Пошук ФОП',
        active: 'Активні',
        inactive: 'Неактивні',
        current: 'Поточний ФОП',
        taxIdMasked: 'РНОКПП {masked}',
        passportMasked: 'Паспорт {masked}',
        fopLine: 'ФОП · {group} група · {taxId}',
        noAlerts: 'без сповіщень',
        taxesToPay: '{amount} ₴ податків до сплати',
        taxesPaid: 'податки сплачено',
        esvDue: 'ЄСВ до {date}',
        closedOn: 'Неактивний · закрито {date}',
        inactiveShort: 'Неактивний',
        nothingFound: 'Нікого не знайдено',
        footnote: 'Перемикання змінює ФОП для всього застосунку: інвойси, облік, податки й налаштування. Користувачі й ролі — спільні для організації. Неактивного ФОП можна відкрити, щоб переглянути історію.',
        newProfile: 'Новий ФОП',
    },

    /** Ще and the language switch */
    more: {
        tagline: 'Облік доходів, інвойси та податки для ФОП 3 групи',
        more: 'Ще',
        fopSettings: 'Налаштування ФОП',
        money: 'Гроші',
        transfersFees: 'Перекази та комісії',
        feesNetIncome: 'Комісії й чистий дохід',
        clientsContracts: 'Клієнти й договори',
        clientsInvoices: 'Клієнти й інвойси',
        usersRoles: 'Користувачі й ролі',
        yourAccount: 'Ваш обліковий запис',
        signOut: 'Вийти',
        signOutQuestion: 'Вийти з PryTax?',
        signOutExplained: 'Щоб продовжити роботу, потрібно буде увійти знову.',
        appLanguage: 'Мова застосунку',
        appLanguageNote: 'Лише інтерфейс і лише для вас. Мова інвойсів — у «Документ інвойсу» та в картці клієнта.',
        appLanguageGuestNote: 'Запам’ятаємо на цьому пристрої. Після входу мову можна змінити в «Ще › Мова застосунку».',
        appLanguageShortNote: 'Лише інтерфейс. Мова інвойсів — у «Документ інвойсу» та в картці клієнта.',
        desktopTagline: 'Ліміт, ЄП, ВЗ і ЄСВ рахуються з кожного надходження. Книга доходів — завжди готова.',
        appLanguageBrowserNote: 'Запам’ятаємо в цьому браузері. Після входу — у бічному меню внизу.',
        appTheme: 'Тема',
        themeLight: 'Світла',
        themeLightHint: 'Світлі поверхні',
        themeDark: 'Темна',
        themeDarkHint: 'Islands Dark — як у PhpStorm',
        themeSystem: 'Як у системі',
        themeSystemHint: 'Перемикається разом з ОС',
        themeNote: 'Зберігається у вашому профілі й діє на всіх пристроях. Інвойси та PDF завжди світлі — для друку.',
        themeGuestNote: 'Запам’ятаємо на цьому пристрої. Після входу тему можна змінити в «Ще › Тема».',
        themeBrowserNote: 'Запам’ятаємо в цьому браузері. Після входу — у бічному меню внизу.',
    },

    /** Сповіщення */
    alerts: {
        notifications: 'Сповіщення',
        notificationSettings: 'Налаштування сповіщень',
        all: 'Усі',
        unreadFilter: 'Непрочитані',
        readHint: 'Сповіщення стає прочитаним, коли ви натискаєте на нього, на його дію або на ✓.',
        noUnreadNotifications: 'Непрочитаних сповіщень немає.',
        noNotifications: 'Сповіщень немає: усе гаразд.',
        showMore: 'Показати ще',
        unread: 'Непрочитане',
        read: 'Прочитано',
        markRead: 'Позначити прочитаним',
    },

    /** Огляд практики */
    overview: {
        incomeIn: 'Дохід {quarter}',
        noInvoicesQuarter: 'Інвойсів за квартал немає.',
        taxableIncome: 'Дохід для податків: {amount}',
        taxesIn: 'Податки {quarter}',
        paidAmount: 'сплачено {amount}',
        sentAmount: 'надіслано {amount}',
        receivedOf: 'отримано {received} з {invoiced}',
    },

    /** «Фільтри» of Облік and Податки (design.md §16.2) */
    filters: {
        title: 'Фільтри',
        reset: 'Скинути',
        apply: 'Застосувати',
        period: 'Період',
        oneQuarter: 'Один рік і один квартал.',
        grouping: 'Групувати',
        wholeYearBadge: '{year} · увесь рік',
        wholeYearHint: 'Увесь рік. Натисніть квартал, щоб обрати лише його.',
        rangeHint: 'Обрано {range}. Інший квартал розширює діапазон; обраний — прибирає його. Прибрати єдиний — увесь рік.',
    },

    /** Sheets, loading and failures, copying a requisite, stepping through periods */
    ui: {
        close: 'Закрити',
        loadingLabel: 'Завантаження',
        loadMoreFailed: 'Не вдалося завантажити далі.',
        notFound: 'Не знайдено: запис видалено, або він належить іншому ФОП.',
        forbidden: 'Недостатньо прав, щоб це переглянути.',
        loadFailed: 'Не вдалося завантажити дані. Перевірте з’єднання і спробуйте ще раз.',
        tryAgain: 'Спробувати ще раз',
        copied: 'Скопійовано',
        copyLabel: 'Копіювати: {label}',
        previous: 'Попередній',
        next: 'Наступний',
        zoom: 'Масштаб',
        zoomOut: 'Зменшити',
        zoomIn: 'Збільшити',
        zoomReset: 'Масштаб {percent} %: повернути до 100 %',
        decrease: 'Менше',
        increase: 'Більше',
    },

    /** A date field */
    dateField: {
        placeholder: 'дд.мм.рррр',
        invalid: 'Дата у форматі дд.мм.рррр',
        notBefore: 'Не раніше {date}',
        notAfter: 'Не пізніше {date}',
        today: 'Сьогодні',
        chooseMonth: 'Обрати місяць і рік',
        previousMonth: 'Попередній місяць',
        nextMonth: 'Наступний місяць',
        previousYear: 'Попередній рік',
        nextYear: 'Наступний рік',
        yesterday: 'Вчора',
        done: 'Готово',
        period: 'Період',
        periodDays: '{from} – {to} · {days} дн.',
        chooseEnd: 'Оберіть кінець періоду',
        rangeHint: 'Торкніться початку, потім кінця. Третій дотик починає новий період.',
        futureUnavailable: 'Майбутні дати недоступні — кошти ще не зараховано.',
        from: 'з',
        to: 'по',
        presets: {
            thisMonth: 'Цей місяць',
            nextMonth: 'Наступний місяць',
            lastMonth: 'Минулий місяць',
            thisQuarter: 'Цей квартал',
        },
        quick: 'Швидко',
        startThenEnd: 'Початок, потім кінець',
        futureShort: 'майбутні — недоступні',
    },
} satisfies Messages;
