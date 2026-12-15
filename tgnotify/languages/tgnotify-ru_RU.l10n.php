<?php
return [
    'language' => 'ru_RU',
    'plural-forms' => 'nplurals=3; plural=(n%10==1 && n%100!=11 ? 0 : n%10>=2 && n%10<=4 && (n%100<10 || n%100>=20) ? 1 : 2);',
    'messages' => [
        '%1$s Delivered to chats: %2$d.' => '%1$s Доставлено в чатов: %2$d.',
        '%d notifications paused because the bot token changed.' => 'Приостановлено из-за смены токена бота: %d.',
        '*New CF7 submission*
Form: {form_title}
{all_fields}' => '*Новая отправка CF7*
Форма: {form_title}
{all_fields}',
        '*New order \\#{order_id}*
Status: {from_status} → {to_status}
Customer: {customer_name}
Phone: {phone}
E\\-mail: {email}
Total: {total}
Items:
{items}
Link: {order_link}' => '*Новый заказ \\#{order_id}*
Статус: {from_status} → {to_status}
Клиент: {customer_name}
Телефон: {phone}
E\\-mail: {email}
Сумма: {total}
Товары:
{items}
Ссылка: {order_link}',
        '+1 202 555 0100' => '+7 900 000-00-00',
        '1 × Sample product
2 × Accessory' => '1 × Тестовый товар
2 × Аксессуар',
        '105.00 USD' => '10 500 ₽',
        '200012345 | Alex
-100123456789 | Work group' => '200012345 | Иван
-100123456789 | Рабочая группа',
        '<b>New CF7 submission</b>
Form: {form_title}
{all_fields}' => '<b>Новая отправка CF7</b>
Форма: {form_title}
{all_fields}',
        '<b>New order #{order_id}</b>
Status: {from_status} → {to_status}
Customer: {customer_name}
Phone: {phone}
E-mail: {email}
Total: {total}
Items:
{items}
Link: {order_link}' => '<b>Новый заказ #{order_id}</b>
Статус: {from_status} → {to_status}
Клиент: {customer_name}
Телефон: {phone}
E-mail: {email}
Сумма: {total}
Товары:
{items}
Ссылка: {order_link}',
        'A message filter failed.' => 'Ошибка фильтра сообщения.',
        'A personal chat ID usually looks like 200012345. Group or channel IDs are negative and often start with -100, for example -100123456789. A public channel may also be specified as @channelusername.' => 'ID личного чата обычно выглядит как 200012345. ID группы или канала отрицательный и часто начинается с -100, например -100123456789. Публичный канал также можно указать в виде @channelusername.',
        'Access denied.' => 'Нет доступа',
        'Add recipient' => 'Добавить получателя',
        'Alex Smith' => 'Иван Иванов',
        'Also notify about subsequent order status changes.' => 'Уведомлять также о последующих изменениях статуса заказа.',
        'An old TGNotify queue worker may still be active.' => 'Возможно, ещё работает обработчик старой очереди TGNotify.',
        'Available placeholders' => 'Доступные плейсхолдеры',
        'Background maintenance scheduling could not be confirmed.' => 'Не удалось подтвердить планирование фонового обслуживания.',
        'Background sending' => 'Фоновая отправка',
        'Bot Token' => 'Токен бота',
        'Bot token or recipients are missing or invalid for this integration.' => 'Токен бота или получатели этой интеграции отсутствуют или указаны неверно.',
        'Bulk Chat ID input' => 'Массовый ввод ID чатов',
        'CF7 message template' => 'Шаблон для сообщений CF7',
        'CF7 test sent.' => 'Тестовая отправка CF7 выполнена.',
        'Cancellation requested for %d notifications. An HTTP request already started cannot be recalled.' => 'Запрошена отмена уведомлений: %d. Уже начатый HTTP-запрос нельзя отозвать.',
        'Chat ID' => 'ID чата',
        'Check for updates' => 'Проверить обновления',
        'Check the chat ID. Use a numeric ID, a negative group/channel ID or @channelusername.' => 'Проверьте ID чата. Допустимы числовой ID, отрицательный ID группы или канала либо @channelusername.',
        'Clear message queue' => 'Очистить очередь сообщений',
        'Close' => 'Закрыть',
        'Contact Form 7 is not installed or active.' => 'Contact Form 7 не установлен или не активен.',
        'Contact Form 7 notifications' => 'Уведомления Contact Form 7',
        'Convert to rows' => 'Преобразовать в строки',
        'Copy token' => 'Скопировать токен',
        'Could not check for updates (GitHub HTTP %d).' => 'Не удалось проверить обновления (GitHub HTTP %d).',
        'Could not check for updates. Check connectivity to GitHub and try again.' => 'Не удалось проверить обновления. Проверьте доступность GitHub и повторите попытку.',
        'Could not copy the token. Show it and copy it manually.' => 'Не удалось скопировать токен. Покажите его и скопируйте вручную.',
        'Create a bot and obtain a token:' => 'Создать бота и получить токен:',
        'Delivery queue is full or busy.' => 'Очередь доставки заполнена или занята.',
        'Delivery queue is nearing capacity.' => 'Очередь доставки близка к заполнению.',
        'Delivery was refused because the database transaction boundary was not safe.' => 'Доставка отклонена из-за небезопасного состояния транзакции базы данных.',
        'Description (name, channel, etc.)' => 'Описание (имя, канал и прочее)',
        'Description and examples' => 'Описание и примеры',
        'Determines how messages are formatted in Telegram. HTML uses tags; MarkdownV2 uses special characters and escaping.' => 'Определяет способ оформления сообщений в Telegram. HTML использует теги, MarkdownV2 — специальные символы и правила экранирования.',
        'Enable Contact Form 7 notifications.' => 'Включить отправку уведомлений из Contact Form 7.',
        'Enable WooCommerce order notifications.' => 'Включить отправку уведомлений о заказах WooCommerce.',
        'Enter IDs separated by newlines, commas or semicolons. Optionally use ID | Name.' => 'Вставьте ID через новую строку, запятую или точку с запятой. При желании используйте формат ID | Имя.',
        'Every minute' => 'Каждую минуту',
        'General settings' => 'Основные настройки',
        'GitHub releases' => 'Релизы на GitHub',
        'GitHub reports a newer release, but WordPress has not offered the update. Check access to WordPress.org and refresh the update check.' => 'На GitHub доступна новая версия, но WordPress не предлагает обновление. Проверьте доступность WordPress.org и повторите проверку.',
        'Go to installed plugins' => 'Перейти к списку плагинов',
        'Hello! I would like to know the delivery time.' => 'Здравствуйте! Хочу узнать про сроки доставки.',
        'Hide token' => 'Скрыть токен',
        'If no forms are selected, notifications are sent for all forms.' => 'Если не выбрано ни одной формы, то уведомления отправляются по всем формам.',
        'In MarkdownV2, escape reserved characters _ * [ ] ( ) ~ ` > # + - = | { } . ! with a backslash. Escape the backslash itself with another backslash.' => 'В MarkdownV2 перед специальными символами _ * [ ] ( ) ~ ` > # + - = | { } . ! необходимо ставить обратную косую черту. Саму обратную косую черту нужно экранировать второй.',
        'Installed version: %s' => 'Установленная версия: %s',
        'Last check: %s' => 'Последняя проверка: %s',
        'Last confirmed successful notification: %s' => 'Последняя подтверждённая успешная доставка: %s',
        'Last result codes: %s' => 'Коды последнего результата: %s',
        'Last unsuccessful or incomplete notification: %s' => 'Последняя неуспешная или неполная доставка: %s',
        'Leave a template empty to use the default for the selected format. Existing custom templates are not converted when the format changes.' => 'Оставьте шаблон пустым, чтобы использовать стандартный шаблон выбранного формата. Сохранённые пользовательские шаблоны при смене формата не преобразуются.',
        'Message formatting' => 'Форматирование сообщений',
        'Message queue:' => 'Очередь сообщений:',
        'Message templates' => 'Шаблоны сообщений',
        'Next cron event: %s' => 'Следующее cron-событие: %s',
        'Next delivery attempt: %s' => 'Ближайшая попытка отправки: %s',
        'No WP-Cron event is scheduled for the queue.' => 'Событие wp-cron для очереди не запланировано.',
        'No delivery attempt is scheduled.' => 'Ближайшая попытка отправки не запланирована.',
        'No eligible release with a valid installation package was found.' => 'Не найден подходящий релиз с корректным установочным пакетом.',
        'No forms available.' => 'Нет доступных форм.',
        'No newer version is available on this channel.' => 'На этом канале нет более новой версии.',
        'No recent update check. Check for updates to refresh the status.' => 'Нет данных о недавней проверке. Проверьте обновления.',
        'No releases have been published on this channel.' => 'На этом канале пока нет опубликованных релизов.',
        'No stable release found (GitHub HTTP 404).' => 'Стабильный релиз не найден (GitHub HTTP 404).',
        'No token to copy.' => 'Нет токена для копирования.',
        'Note:' => 'Внимание:',
        'Notification accepted, but delivery scheduling could not be confirmed.' => 'Уведомление принято, но планирование доставки не подтверждено.',
        'Notification added to the delivery queue.' => 'Сообщение добавлено в очередь отправки.',
        'Notification recipients' => 'Получатели уведомлений',
        'Notifications awaiting delivery: %d.' => 'Ожидают отправки: %d.',
        'Old TGNotify queue data remains. Finish or explicitly clear it on the previous version before switching delivery.' => 'Сохранились данные старой очереди TGNotify. Дождитесь её обработки или явно очистите её на предыдущей версии перед переключением доставки.',
        'Oldest queued notification: %s' => 'Самое раннее уведомление в очереди: %s',
        'Only new status events are affected; accepted notifications remain in the queue.' => 'Настройка влияет только на новые события изменения статуса; уже принятые уведомления остаются в очереди.',
        'Order notification metadata could not be saved.' => 'Не удалось сохранить метаданные уведомления о заказе.',
        'Plugin updates' => 'Обновления плагина',
        'Ready: %1$d; delayed: %2$d; processing: %3$d; cancelling: %4$d; expired: %5$d.' => 'Готовы: %1$d; отложены: %2$d; обрабатываются: %3$d; отменяются: %4$d; просрочены: %5$d.',
        'Recent delivery problem' => 'Недавняя проблема доставки',
        'Remove' => 'Удалить',
        'Remove this recipient?' => 'Удалить этого получателя?',
        'Repeated delivery failures have been observed over at least ten minutes.' => 'Повторные ошибки доставки наблюдаются в течение как минимум десяти минут.',
        'Save settings' => 'Сохранить настройки',
        'Select CF7 forms for notifications' => 'Выберите формы CF7 для уведомлений',
        'Send a test CF7 form' => 'Отправить тестовую форму CF7',
        'Send a test order' => 'Отправить тестовый заказ',
        'Send in the background without waiting for Telegram in the current request.' => 'Не блокировать выполнение запроса (отправка через фон).',
        'Send sample form data using the current CF7 template.' => 'Сгенерирует пример отправки формы и проверит текущий шаблон CF7.',
        'Send sample order data using the current template.' => 'Подставит пример данных заказа и отправит сообщение по текущему шаблону.',
        'Send test' => 'Отправить тест',
        'Settings' => 'Настройки',
        'Show token' => 'Показать токен',
        'Stable' => 'Стабильный',
        'TGNotify' => 'TGNotify',
        'TGNotify cannot verify an overridden update download.' => 'TGNotify не может проверить переопределённую загрузку обновления.',
        'TGNotify could not complete a delivery operation.' => 'TGNotify не удалось завершить операцию доставки.',
        'TGNotify could not complete the delivery operation.' => 'TGNotify не удалось завершить операцию доставки.',
        'TGNotify could not register the notification.' => 'TGNotify не удалось зарегистрировать уведомление.',
        'TGNotify delivery is busy.' => 'Система доставки TGNotify занята.',
        'TGNotify delivery scheduling is unavailable.' => 'Планирование доставки TGNotify недоступно.',
        'TGNotify recipient configuration is unavailable.' => 'Настройки получателей TGNotify недоступны.',
        'TGNotify update checksum does not match.' => 'Контрольная сумма обновления TGNotify не совпадает.',
        'TGNotify update is no longer newer than the installed version. Check for updates again.' => 'Предложенное обновление TGNotify уже не новее установленной версии. Повторите проверку обновлений.',
        'TGNotify update metadata is missing or invalid. Check for updates again.' => 'Метаданные обновления TGNotify отсутствуют или некорректны. Повторите проверку обновлений.',
        'Telegram allows 4096 characters after formatting. Oversized messages are refused without truncation or splitting.' => 'Telegram допускает 4096 символов после форматирования. Сообщения сверх лимита отклоняются без обрезания или разделения.',
        'Telegram delivery was not fully confirmed.' => 'Доставка в Telegram подтверждена не полностью.',
        'Telegram delivery was not fully confirmed. Delivered: %d.' => 'Доставка в Telegram подтверждена не полностью. Доставлено: %d.',
        'Telegram message exceeds 4096 characters after formatting. No message was sent.' => 'Сообщение превышает 4096 символов после форматирования. Сообщение не отправлено.',
        'Telegram message exceeds 4096 characters after formatting. Shorten the message template or select fewer fields.' => 'Сообщение превышает 4096 символов после форматирования. Сократите шаблон или выберите меньше полей.',
        'Telegram refused an oversized message (4096 characters after formatting).' => 'Telegram отклонил слишком длинное сообщение (лимит — 4096 символов после форматирования).',
        'Telegram refused an oversized message. Shorten the template or select fewer fields.' => 'Telegram отклонил слишком длинное сообщение. Сократите шаблон или выберите меньше полей.',
        'Test actions' => 'Тестовые действия',
        'Test form' => 'Тестовая форма',
        'Test message' => 'Тестовое сообщение',
        'Test order sent.' => 'Тестовый заказ отправлен.',
        'Test sent.' => 'Тест отправлен.',
        'Testing' => 'Тестовый',
        'The TGNOTIFY_CHAT_IDS constant overrides delivery recipients. The saved rows remain available as labels and fallback configuration.' => 'При отправке используется список из константы TGNOTIFY_CHAT_IDS. Строки ниже сохраняются как подписи и резервная конфигурация.',
        'The TGNotify delivery table is unavailable or incompatible.' => 'Таблица доставки TGNotify недоступна или несовместима.',
        'The TGNotify update package has an unexpected structure or version.' => 'Неожиданная структура или версия установочного пакета TGNotify.',
        'The description is used only in the administration area and is not sent to Telegram.' => 'Произвольное имя используется только в админке и не передаётся в Telegram.',
        'The message queue is empty.' => 'Очередь сообщений пуста.',
        'The notification is empty or invalid.' => 'Уведомление пустое или некорректное.',
        'The notification is invalid or exceeds the queue size limit.' => 'Уведомление некорректно или превышает ограничение размера очереди.',
        'The token is defined by TGNOTIFY_BOT_TOKEN and is not shown in the interface.' => 'Токен задан через константу TGNOTIFY_BOT_TOKEN и не выводится в интерфейсе.',
        'Token copied.' => 'Токен скопирован.',
        'Token from BotFather, for example 123456:ABC-DEF...' => 'Токен от BotFather, например 123456:ABC-DEF...',
        'Update available: %s.' => 'Доступно обновление: %s.',
        'Update channel: %s' => 'Канал обновлений: %s',
        'Use placeholders that will be replaced with actual values.' => 'Используйте плейсхолдеры, которые будут заменены реальными значениями.',
        'Version %s requires a newer WordPress or PHP version.' => 'Версия %s требует более новой версии WordPress или PHP.',
        'WooCommerce notifications' => 'Уведомления WooCommerce',
        'WooCommerce order template' => 'Шаблон для заказов WooCommerce',
        'WooCommerce status changes' => 'Изменения статусов WooCommerce',
        'You are not allowed to update plugins.' => 'У вас нет прав на обновление плагинов.',
        'c0dx: TGNotify' => 'c0dx: TGNotify',
    ],
];
