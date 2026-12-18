# AGENTS.md — skeeks/cms-ai-service

Общие правила пакетов SkeekS — умение `skeeks-cms-package-development` (`references/ai-engine.md`,
`ai-read-api.md`, `ai-actions.md`, `package-migrations.md`, `package-dependencies.md`). Здесь —
только договоры этого пакета.

- Включение и права — один класс `AiAccess`. Любая новая точка входа (контроллер, операция
  `ChatApi`, инструмент MCP/REST, мост исполнителя) проверяет `AiAccess::ensure()` или
  `AiAccess::allowed()`; проверка «не гость» правом не считается. Выключено (`configured()` —
  нет `executorUrl`, движка или ключа) — 404, нет права — 403, чужой чат — 404.
- Проектные значения — только параметры `cmsAi` группы параметров проекта; конфиг пакета
  (`src/config/common.php`) переносит их в `Yii::$app->params`. Тип задания `cms-ai.run` и полоса
  `ai-agent` регистрируются только при `executorUrl`. Ключ связи — `SKEEKS_AI_BRIDGE_KEY` или файл
  `bridgeKeyFile`, никогда не в params и не в выводе.
- Права движков создаются из `cmsAi.engines` (`AiAccess::rbacConfig()`); новый движок — `rbac/init`.
- Владение: каждая операция с `chatId` сначала `find()` (владелец и сайт), потом блокировка и
  поиск по ключу повтора; запуск ищется только внутри своего чата.
- Инструменты для исполнителя перечислены в `TaskToolProvider::TOOLS` и закрыты правом через
  `cmsMcp.toolPermissions`. Инструменты панели (файлы проекта, черновики) — в `skeeks/cms-ai`;
  этот пакет классы `skeeks\cms\ai\*` не использует.
- Новые миграции — по `package-migrations.md` (повторяемый `safeUp`, честный `safeDown`);
  проверка — `tests/migrations-db.php`.
- Перед выпуском — все сценарии из README на стенде; тексты выпуска — для клиентов, по-русски.
