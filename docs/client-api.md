# Интерфейс `skeeks-ai`: чат клиента

Для пакета `cms-ai-client` (сайт `skeeks-ai.ru`). К интерфейсу обращается **сервер сайта**, не браузер: ключ человека в страницу не попадает. Код — `ClientApiController`, вход — `ClientSite`; проверка — `tests/client-api-http.php`.

## Вход

Один постоянный клиент сервера входа CRM, `client_id` = `skeeks-ai-site`. Заводится на CRM:

```
php yii cms-ai-client/site --redirect=https://skeeks-ai.ru/<путь возврата>   # первый раз: секрет показывается один раз
php yii cms-ai-client/site --new-secret                                      # новый секрет, прежний сразу перестаёт действовать; люди остаются в системе
php yii cms-ai-client/site                                                   # что заведено, без секрета
```

Адрес возврата — только `https://`; `http://localhost` и `http://127.0.0.1` принимаются на стенде. Секрет хранится в настройках сайта вне репозитория.

1. Сайт запоминает в своём сеансе случайные `state` и `code_verifier` и отправляет браузер на `GET <CRM>/cms/oauth/authorize` с `response_type=code`, `client_id`, `redirect_uri` (точно как заведён), `resource=<CRM>/ai-client`, `scope=skeeks-ai.chat`, `state`, `code_challenge` (S256 от `code_verifier`), `code_challenge_method=S256`.
2. CRM просит войти и показывает экран согласия. Он показывается при каждом входе.
3. Человек возвращается с `code` и `state` или с `error=access_denied`. Сайт сверяет `state` со своим сеансом: не совпал — вход не продолжать.
4. `POST <CRM>/cms/oauth/token`: `grant_type=authorization_code`, `code`, `redirect_uri`, `code_verifier`, `client_id`, `client_secret`. Код живёт 5 минут и годится один раз.
5. Ответ: `access_token`, `expires_in` (секунд), `refresh_token`, `refresh_token_expires_in`. Хранить в сеансе сайта в зашифрованном виде.

**Обновление.** До конца срока или после ответа 401 — `POST /cms/oauth/token` с `grant_type=refresh_token`, `refresh_token`, `client_id`, `client_secret`. Приходит новая пара. Прежний `refresh_token` использовать второй раз нельзя: сервер сочтёт его украденным и закроет сеанс. Поэтому обновление — под блокировкой сеанса, новая пара сохраняется до первого запроса с ней. Ответ 400 — сеанс закрыт, нужен новый вход.

**Выход.** `POST /ai-client/logout`, затем сайт удаляет свой сеанс. Закрывается только этот сеанс, другие устройства работают. Человек может закрыть все сеансы сам: профиль SkeekS, «Подключённые приложения».

При входе администратора «от имени пользователя» ключ не выдаётся. Ключ чата не открывает REST CRM и MCP; ключи REST, MCP и других приложений не открывают чат.

## Запросы

`GET|POST <CRM>/ai-client/<операция>?profile=<профиль>`, заголовок `Authorization: Bearer <access_token>`. Тело POST — JSON до 256 КБ. `profile` нужен везде, кроме `profiles`, `logout` и `request`; берётся из ответа `profiles` и проверяется в каждом запросе. Cookie не используются и не ставятся.

### Ошибки

`{"error": "текст для человека", "code": "…"}`. Текст можно показывать как есть.

| HTTP | `code` | Что делать |
|---|---|---|
| 400 | `bad_request` | показать текст |
| 401 | `unauthorized` | обновить ключ, не вышло — вход |
| 403 | `door_closed` | экран «Доступ скоро откроется»; работают только `request` и `logout` |
| 403 | `forbidden` | нет права на это действие |
| 404 | `not_found` | нет или чужое — не различаются; если профиль пропал, заново спросить `profiles` |
| 405 | `method` | ошибка сайта: не тот метод |
| 409 | `conflict` | состояние изменилось или действие сейчас невозможно; показать текст, перечитать чат |
| 410 | `gone` | файл удалён по сроку или вместе с проектом |
| 413 | `too_large` | файл или запрос слишком большой |
| 429 | `limit` | закончились юниты, уже идёт поручение или заявок на сегодня достаточно; показать текст |
| 503, 507 | `unavailable`, `no_space` | повторить позже |
| 500 | `failed` | повторить позже |

## Профили

`GET profiles` → `person` {id, name}, `profiles` [{key, kind: `company`|`personal`, name, service, active, reason, balance, termEnd, termEndText, default, gift?}].

- `active: false` — новые поручения не принимаются, причина в `reason`; чаты можно читать.
- У личного профиля без услуги `key` = `personal`; `gift` {units, days} — что появится с первым сообщением, `null` — подарка не будет, причина в `reason`. После первого сообщения `message` возвращает `profile` — дальше использовать его; `personal` тоже продолжает работать.
- При первом входе открывать профиль с `default: true`, дальше — последний выбор человека.

Входит тот, у кого есть доступ к услуге SkeekS AI, своей или компании, и тот, кого впустила настройка CRM. Поэтому:

- брать профиль из `profiles`, а не предполагать `personal`: у того, кому доступна услуга компании, личного профиля без услуги нет. Список впущенного человека не бывает пустым, ровно один профиль — `default`;
- запомненный `personal` или номер может ответить 404 — заново спросить `profiles` и открыть `default`;
- все профили с `active: false` — показать `reason`: чаты читаются, поручения закрыты;
- доступ могут забрать посреди работы: следующий запрос, в том числе опрос `events`, ответит `door_closed` или 404, начатое поручение остановится.

## Заявка

`POST request` — заявка вошедшего человека, она становится сделкой CRM. Работает и при закрытой двери. Гость заявку не оставляет: сначала вход.

| Поле | |
|---|---|
| `kind` | `access` — открыть доступ, `tariff` — выбрать тариф |
| `key` | ключ повтора, как `clientKey`: создаётся один раз на заявку |
| `consent` | `accepted`: `true` (не строка), `document` — адрес документа `https://…`, `version` — его версия. Без согласия — 400 |
| `phone`, `comment` | необязательно; комментарий до 1000 знаков |
| `profile` (в адресе) | необязательно: для какой услуги нужен тариф |

Ответ всегда `{"accepted": true}`, в том числе на повтор: номер и состояние сделки не сообщаются. Время согласия ставит CRM. Имя и подтверждённые контакты CRM берёт из учётной записи, поэтому спрашивать их не нужно. Пределы: 3 заявки в сутки на человека и общий суточный.

## Заявка гостя

`POST site-request` — человек без входа описал сайт на странице `skeeks-site.ru`; заявка становится сделкой. Единственная операция без ключа человека: сайт подписывается своим номером (`skeeks-ai-site` или `skeeks-site`) и секретом, `Authorization: Basic base64(clientId:secret)`. Неверная подпись или выключенный клиент — 401. Больше этой подписью ничего не открыть.

| Поле | |
|---|---|
| `key` | ключ повтора, 16–64 знака `A-Za-z0-9_-`: повтор ничего не создаёт |
| `visitor` | хеш адреса посетителя, 16–64 знака `0-9a-f`; сам адрес не присылать |
| `text` | описание, 3–3000 знаков |
| `name`, `phone` | как обращаться (до 100 знаков) и настоящий номер |
| `consent` | как в «Заявке» |
| `page`, `utm` | необязательно: адрес страницы и её метки `utm_*` |

Ответ — `{"accepted": true}`, в том числе на повтор и на те же слова с тем же телефоном за день. 400 — поле, 429 — предел: `error` можно показать человеку.

## Разговор гостя

`POST site-talk` — разговор с помощником до входа на `skeeks-site.ru` (`docs/site-talk.md`). Подпись сайта — как в «Заявке гостя». Ключ разговора придумывает сайт: 32 случайных байта, base64url без `=`, 43 знака. Хранит его только браузер посетителя.

| `op` | Поля | Ответ |
|---|---|---|
| `state` | `key`, если есть | `on` — можно ли начать, `talk` — разговор или `null` |
| `say` | `key`, `id` (номер сообщения, 16–40 знаков; повтор отдаёт сохранённый ответ), `text` до 2000 знаков, `terms` — условия словами сайта; для первого ещё `consent`, `visitor` и `browser` (хеши, 16–64 знака `0-9a-f`), `page`, `utm` | `talk`; `form.reason` без `talk` — разговор не начат |
| `save` | `key`, `field`, `value` — строка, пустая: этого нет | `talk` |
| `send` | `key`, `name`, `phone` или `email`, `consent`, `text` — слова из формы, если разговор не закончен | `accepted` |
| `mail` | `key`, `email` — почта для ссылки на сайт, после `send` и один раз; пишется в сделку, не в учётную запись | `talk` |
| `drop` | `key` | `dropped` |
| `look` | `key` | `talk`: спрашивать раз в 2–3 секунды, пока `talk.looking` |
| `picture` | `key`, `n` образца | `picture` — `data:image/jpeg;base64,…`; нет снимка — 404 |
| `unfile` | `key`, `n` | `talk` без этого файла; нет такого — 404 |

**Файл** (с «Не выпущено») — тот же адрес, `multipart/form-data`: `data` — JSON с `key`, `file` (имя, как у человека), `visitor`, `browser`, `page`, `utm`, для нового разговора ещё `consent`; `file` — сам файл. Ответ: `n` — номер файла и `talk`, или `form: {reason}`, как у `say`. Отказ словами: 400 — не тот вид или файлов уже десять, 413 — больше 10 МБ, 429 — предел адреса или суток, 503 — нет места. В `say` номера идут списком `files`.

В `state` есть `files: {max, size}` или `null` — файлы не принимаются. В `talk`: `files` — `[{n, name, kind, size, for, title, sent, read}]` (`sent` — ушёл с сообщением, `read` — у документа есть текст), у сообщения `files` — имена, `offer: {can, gap}` — можно ли предлагать «Создать сайт» и чего ещё нет.

**После отправки** (с «Не выпущено») `state` по тому же ключу ещё сутки отдаёт `talk`: `state` = `sent`, `chats` — `[{channel, title, url, on}]` (`url` — одноразовая ссылка на бота, привязывает чат к сделке; `on` — уже открыта), `contacts` — куда ответим, со скрытыми знаками, `mail` — спросить ли почту, `until`. Ссылки делаются один раз при `send`; нет `skeeks/cms-communication`, бота или приёма сообщений — `chats` пуст. `url` — ключ к сделке: показывать только тому, чей разговор, не писать в журнал.

`talk`: `state` (`talk`, `sent`), `messages` [`role`, `text`, `sample`? — номер образца, снимок которого показать], `samples` [`n`, `host`, `state`: `looking`, `done`, `failed`, `closed`; `sign`, `picture` — есть ли снимок], `looking`, `options`, `rows` — строки брифа, как на карточке в чате, `missing`, `ready`, `finish` — пора показать список, `stuck` — больше не спрашиваем, `left` — сколько сообщений осталось, `phone`, `email` — чем заполнить форму, `until`, `form.reason` — показать форму: `off`, `cost`, `engine`, `answer`, `length`; у неначатого ещё `limit`, `day`.

### Отправка вошедшим

Ключ человека, выданный сайту `skeeks-site`, открывает только эти две операции и `logout`; остальные — 404, даже допущенному в чат. Допуск для них не нужен.

| Операция | Поля | Ответ |
|---|---|---|
| `GET talk-person` | — | `name`, `contacts` — подтверждённые телефоны и почты, показаны не целиком |
| `POST talk-send` | `key`, `name`, `consent`, `text`; `phone` или `email` — только если `contacts` пуст | `accepted` |

Кто человек, говорит только ключ. Сделка та же, что у `send`: она одна, кто бы и как её ни отправил.

404 — разговора нет: чужой, просроченный и несуществующий ключ не различаются. 409 — помощник ещё отвечает на прошлое сообщение. 503 — повторить то же сообщение с тем же `id`.

## Чаты

| Операция | Параметры | Ответ |
|---|---|---|
| `GET sidebar` | `recent`? | `pinned`, `projects` (с последними чатами), `recent`, `recentMore`, `closed` |
| `GET search` | `q` | `projects`, `chats`, `more` |
| `GET new` | `project`? | состояние ещё не начатого чата |
| `GET chat` | `chat` | состояние чата и `poll` |
| `GET events` | `chat`, `after` — номер последнего события | `events` [{id, run, type, text, at}], `run`, `poll` |
| `POST message` | `message` (до 1800 знаков), `clientKey` (16–64 знака `A-Za-z0-9_-`), `chatId` или `project`?, `model`?, `approval`? | {id, status, chatId, profile, poll} |
| `POST steer` | `chatId`, `runId`, `message` | дополнение к идущему поручению |
| `POST cancel` | `chatId`, `runId` | остановка |
| `POST confirm`, `reject` | `chatId`, `id` действия из `pending` | |
| `POST memory-save` | `chatId`, `id`, `texts`? {номер изменения: свой текст} | `memoryProposal` |
| `POST memory-dismiss` | `chatId`, `id` | |
| `POST brief-save` | `chatId`, `revision`, `field`, `value` (пустое — «этого нет») | `brief`; `409` — бриф уже другой |
| `POST brief-build` | `chatId`, `revision`, `each`? — спрашивать о каждом шаге | поручение сборки |
| `POST approval` | `chatId`, `mode`: `ask`\|`auto` | `approval` |
| `GET revert-plan` | `chat`, `message` | что вернётся |
| `POST revert` | `chatId`, `message` | поручение возврата |
| `POST rename`, `pin`, `move`, `delete` | `chatId` и `title` / `pinned` / `project` (число или `null`) | |
| `GET usage` | `chat`? | расход в юнитах: `mine`, `mineByChat`, `mineByProject`, `units`, `limits` |

- **Состояние чата**: `chatId`, `title`, `history`, `files`, `models` [{code, title, available, reason?, note?}], `model`, `modelNotice`, `resume`, `units`, `limitNotice`, `engineLimits`, `approval`, `pending`, `actions`, `proposal`, `memoryProposal`, `brief`, `run`, `events`, `steps`, `runStats`, `context`, `project`, `workspace`, `moving`. Имён движков и токенов нет. `available: false` — модель доступна только в новом чате.
- **Модель**: `available: false` без `reason` — модель другого движка, её не показывать. С `reason` — для этого чата закрыта: пункт показать недоступным с пометкой `note` («не для сайта»), `reason` — полная фраза. `model` — что выбрать сейчас. `modelNotice` (строка или `null`) — чат работал на модели, которая ему больше не подходит, и выбрана другая: **показать обязательно**, замена не должна быть незаметной. `message` с закрытой моделью, а в таком чате и без `model`, отвечает 409 со словами.
- **`resume`** (`null` или {`after`, `costs`: {код модели: {`units`, `text`}}}): продолжение чата после перерыва обойдётся дорого. Показать под полем через `after` секунд (0 — уже), если для выбранной модели есть строка в `costs`: примерно `text` юнитов, и предложить новый чат в том же проекте. Отправку не задерживать.
- **`memoryProposal`** (`null` или {`id`, `messageId`, `changes` [{`section`: `instructions`\|`skills`, `action`: `add`\|`replace`\|`remove`, `old`?, `text`?}], `note`, `saved`, `canSave`, `reason`}): помощник предлагает запись в память проекта. Показать карточкой под ответом `messageId` весь текст **только как текст**, с кнопками «Сохранить», «Изменить» (меняется только `text`) и «Не нужно». `canSave: false` — без «Сохранить», с `reason`. `saved: true` — «Сохранено в памяти проекта». 409 — сказать словами и оставить карточку: память изменилась или предложение устарело.
- **`brief`** (`null` или {`rows` [{`field`, `title`, `value`, `by`: `said`\|`seen`\|`chosen`, `edit`: `text`\|`one`\|`null`, `now`?, `options`?, `open`?, `note`?}], `ready`, `missing`, `state`: `talk`\|`build`\|`made`, `revision`, `canSave`, `open`, `working`}): бриф сайта проекта. Показать в конце чата, значения — **только как текст**. `by: chosen` — «выбрали за вас», `open` строки — «увидят все», `value: null` — нужно указать. Кнопки сборки — при `ready`, `canSave` и без `working`. Событие типа `brief` — взять состояние заново.
- **`engineLimits`** (`null` или {код модели: {`text`, `left`}}): модель временно недоступна, ещё `left` секунд. Пока выбрана такая модель, показать `text` под полем и не отправлять, набранное сохранить. Через `left` секунд убрать самим. С остатком юнитов не связано, тариф не предлагать. `message` и `confirm` в это время отвечают 429 с тем же текстом.
- **Повтор.** `clientKey` создаётся один раз на сообщение. Повтор с тем же ключом возвращает то же поручение: при обрыве связи повторять именно так.
- **Вложения**: `multipart/form-data`, поле `data` — тот же JSON, файлы — `files[]`, до 4 файлов по 25 МБ.
- `units.refusal` известен заранее: пока он есть, поле ввода закрыть и показать его. `units.gift` — подарок с первым сообщением.
- `run.status`: `queued` — ждёт очереди (поручения всех клиентов выполняются по одному, ожидание до 30 минут), `running`, `succeeded`, `failed`, `canceled`.

### Как часто спрашивать о ходе работы

Темп задаёт сервер: `poll` — через сколько миллисекунд спросить `events` снова, `null` — ничего не выполняется, не спрашивать. Сейчас: в очереди 8 с, в работе 2 с первые 20 секунд, 4 с до двух минут, дальше 8 с.

- Спрашивать только об открытом чате и не посылать новый запрос, пока не пришёл ответ.
- Вкладка скрыта — раз в 30 секунд, при возвращении на вкладку спросить сразу.
- При ошибке сети или 5xx удваивать паузу до минуты.

Замер 23.12.2026 на стенде в Docker (без отладки, с кешем): один ответ — около 150 мс, столько же занимает пустой ответ сайта; 26 запросов к базе. Опрос раз в 2 секунды: 1 чат — 0,08 ядра, 5 чатов — 0,41, 20 чатов — 1,41, без ошибок. Нагрузку определяет частота, а не сам опрос. На боевом измерить заново.

## Файлы

`chat` — черновик чата, `project` — проект; указывается одно из двух.

| Операция | Параметры |
|---|---|
| `GET files` | список: `files` [{path, name, size, kind, sha, …}], `canWrite`, `usage` |
| `GET file` | `path` → байты; заголовок `X-Skeeks-AI-Sha` — версия |
| `GET attachment` | `chat`, `id` → байты вложения |
| `GET archive` | `path`? → ZIP |
| `GET diff` | `chat`, `path`? |
| `POST file-upload` | в адресе `path`, `chat` или `project`, `expect` (версия, которую заменяем; `none` — файла не должно быть); тело — байты файла, до 50 МБ |
| `POST file-delete` | `path`, `chatId` или `project` |
| `POST file-transfer`, `file-refresh` | `chatId`, `files`?, `resolutions`? |
| `POST file-dismiss` | `chatId` |
| `POST file-save` | `chatId`, `id` вложения, `path` |
| `GET trash`, `POST trash-files`, `trash-restore` | `project`; `confirm` — название проекта; `id` записи |

Показывать на странице можно только растровые картинки, остальное приходит на сохранение. HTML клиента сайт показывает лишь в рамке с пустым `sandbox`, никогда — по адресу самого сайта. Сервер сайта передаёт байты потоком и сохраняет заголовки `Content-Disposition`, `Content-Security-Policy` и `X-Content-Type-Options`.

## Проекты

| Операция | Параметры |
|---|---|
| `GET projects` | `state`: `active`, `archived`, `deleted` |
| `GET project`, `project-chats` | `project`, `offset`? |
| `GET project-people` | `project`, `q`? — кого можно добавить |
| `GET project-settings`, `POST project-settings-save` | `project`; `instructions`, `skills`, `revision` |
| `GET project-sites` | `q`? — сайты, которые студия открыла услуге |
| `POST project-create` | `name`, `description`?, `key` (как `clientKey`), `site`? |
| `POST project-update` | `project`, `name`?, `description`? |
| `POST project-archive`, `project-unarchive`, `project-restore` | `project` |
| `POST project-delete` | `project`, `confirm` — название |
| `POST project-member-add`, `project-member-remove` | `project`, `user` |
| `POST project-site` | `project`, `site` (`quick_site:5`) или `null` — снять |

Проект: `id`, `name`, `description`, `state`, `role`, `canEdit`, `canManage`, `members`, `site`, `canChooseSite`. До первого сообщения в личном профиле проект создать нельзя (409).
