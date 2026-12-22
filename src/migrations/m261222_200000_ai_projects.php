<?php

use yii\db\Expression;
use yii\db\Migration;
use yii\db\Query;

/**
 * Projects of SkeekS AI as records of their own (platform-plan crm/ai-projects.md, sections 5 and 6; step П1). Until now
 * a project was a site: its number was `site_id` in every table.
 *
 * - cms_ai_project gets its own number `id`, the kind (project / personal / common), name, description, author, unit
 *   account, state and `source_key` (unique: the key of its creator, a repeated creation finds the same project). `site_id`
 *   stays as the installation site the project belongs to and is no longer unique;
 * - cms_ai_project_member, cms_ai_project_link — members and links to CRM records (links are only stored in П1);
 * - ai_project_id in every table where the project was `site_id`, filled with the same number; it is the key now. The old
 *   columns stay, nothing reads them any more;
 * - cms_ai_chat.move_project_id — the chat is on its way to this project: its files at the executor still lie under
 *   ai_project_id. The move is finished by the service at the chat's next use or by the daily reconciliation (Projects).
 *
 * Existing data. The project of a site keeps its number, so folders, attachment keys and the trash stay where they are;
 * numbers of new projects start far above the numbers of sites. A site with rules, skills or files (the service file
 * `.gitignore` is not one; files waiting in the trash are) becomes an ordinary project named after the site, its members
 * — everybody with a chat there; any other one a hidden `common`. A CRM project chosen in a chat becomes a project of the
 * same name linked to it; a chat that has something at the executor gets there by move_project_id, the others at once.
 * The executor is never asked.
 *
 * Repeatable: every step adds only what is missing; only rows without ai_project_id (a project without a kind) are
 * decided, so a second run changes nothing people made since. The down returns the former keys and refuses once there is
 * anything the former scheme cannot hold: projects, members or links made by people, chats living in new projects.
 */
class m261222_200000_ai_projects extends Migration
{
    private const PROJECT = '{{%cms_ai_project}}';
    private const MEMBER = '{{%cms_ai_project_member}}';
    private const LINK = '{{%cms_ai_project_link}}';
    private const CHAT = '{{%cms_ai_chat}}';
    /** Numbers of new projects start here or at the next million above every site. */
    private const FIRST = 1000000;

    /** Tables where the project was site_id: [table => [required, index name => [old columns, new columns, unique]]]. */
    private const TABLES = [
        '{{%cms_ai_workspace}}' => [true, ['ai_workspace_site' => [['site_id'], ['ai_project_id'], true]]],
        '{{%cms_ai_workspace_file}}' => [true, ['ai_workspace_file_path' => [['site_id', 'path'], ['ai_project_id', 'path'], true]]],
        '{{%cms_ai_workspace_trash}}' => [true, ['ai_workspace_trash_site' => [['site_id', 'state'], ['ai_project_id', 'state'], false]]],
        '{{%cms_ai_project_rules_edition}}' => [true, ['ai_project_rules_edition' => [['site_id', 'revision'], ['ai_project_id', 'revision'], true]]],
        '{{%cms_ai_project_file_log}}' => [false, []],
        '{{%cms_ai_unit_entry}}' => [false, []],
    ];

    public function safeUp()
    {
        $options = $this->db->driverName === 'mysql' ? 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE=InnoDB' : null;

        // 1. The project's own number: the former projects keep theirs.
        if ($this->column(self::PROJECT, 'id') === null) {
            $this->execute('ALTER TABLE ' . self::PROJECT . ' ADD COLUMN `id` INT NULL FIRST');
        }
        if (!$this->isKey(self::PROJECT, 'id')) {
            $this->execute('UPDATE ' . self::PROJECT . ' SET id = site_id WHERE id IS NULL');
            $this->execute('ALTER TABLE ' . self::PROJECT . ' DROP PRIMARY KEY, MODIFY `id` INT NOT NULL AUTO_INCREMENT, ADD PRIMARY KEY (`id`)');
        }
        foreach ([
            'kind' => 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL',
            'name' => $this->string(120),
            'description' => $this->text(),
            'owner_id' => $this->integer(),
            'account_id' => $this->integer(),
            'state' => "VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'active'",
            'state_at' => $this->integer(),
            'created_at' => $this->integer(),
            'source_key' => 'VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL',
        ] as $name => $type) {
            if ($this->column(self::PROJECT, $name) === null) {
                $this->addColumn(self::PROJECT, $name, $type);
            }
        }
        $this->index(self::PROJECT, 'ai_project_source', ['source_key'], true);
        $this->index(self::PROJECT, 'ai_project_site', ['site_id', 'kind', 'state'], false);

        // 2. Members and links.
        if ($this->db->getTableSchema(self::MEMBER, true) === null) {
            $this->createTable(self::MEMBER, [
                'id' => $this->primaryKey(),
                'ai_project_id' => $this->integer()->notNull(),
                'user_id' => $this->integer()->notNull(),
                'role' => "VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'member'",
                'added_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
            ], $options);
        }
        $this->index(self::MEMBER, 'ai_project_member_user', ['ai_project_id', 'user_id'], true);
        $this->index(self::MEMBER, 'ai_project_member_projects', ['user_id'], false);
        $this->foreignKey('ai_project_member_project', self::MEMBER);
        if ($this->db->getTableSchema(self::LINK, true) === null) {
            $this->createTable(self::LINK, [
                'id' => $this->primaryKey(),
                'ai_project_id' => $this->integer()->notNull(),
                'kind' => 'VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL',
                'record_id' => $this->integer()->notNull(),
                'created_by' => $this->integer(),
                'created_at' => $this->integer()->notNull(),
            ], $options);
        }
        $this->index(self::LINK, 'ai_project_link_record', ['ai_project_id', 'kind', 'record_id'], true);
        $this->index(self::LINK, 'ai_project_link_kind', ['kind', 'record_id'], false);
        $this->foreignKey('ai_project_link_project', self::LINK);

        // 3. The project's number in the other tables, empty until it is filled below.
        foreach (array_merge([self::CHAT], array_keys(self::TABLES)) as $table) {
            if ($this->db->getTableSchema($table, true) !== null && $this->column($table, 'ai_project_id') === null) {
                $this->execute("ALTER TABLE $table ADD COLUMN `ai_project_id` INT NULL AFTER `site_id`");
            }
        }
        if ($this->column(self::CHAT, 'move_project_id') === null) {
            $this->execute('ALTER TABLE ' . self::CHAT . ' ADD COLUMN `move_project_id` INT NULL AFTER `ai_project_id`');
        }

        // 4. Data, then the new keys.
        $this->sites();
        $this->numbers();
        $this->crmProjects();
        foreach (self::TABLES as $table => $x) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->execute("UPDATE $table SET ai_project_id = site_id WHERE ai_project_id IS NULL AND site_id IS NOT NULL");
            }
        }
        $this->execute('UPDATE ' . self::CHAT . ' SET ai_project_id = site_id WHERE ai_project_id IS NULL');

        $this->required(self::PROJECT, 'kind', 'VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
        $this->required(self::PROJECT, 'name', $this->string(120)->notNull());
        $this->required(self::PROJECT, 'created_at', $this->integer()->notNull());
        $this->required(self::CHAT, 'ai_project_id', $this->integer()->notNull());
        $this->index(self::CHAT, 'ai_chat_ai_project', ['ai_project_id', 'owner_id', 'updated_at'], false);
        foreach (self::TABLES as $table => [$required, $indexes]) {
            if ($this->db->getTableSchema($table, true) === null) {
                continue;
            }
            if ($required) {
                $this->required($table, 'ai_project_id', $this->integer()->notNull());
            }
            foreach ($indexes as $name => [, $columns, $unique]) {
                $this->index($table, $name, $columns, $unique);
            }
        }
    }

    public function safeDown()
    {
        if ($this->column(self::PROJECT, 'id') === null) {
            return true;
        }
        if (($why = $this->irreversible()) !== null) {
            echo "Откат невозможен: $why. Восстановите копию базы.\n";
            return false;
        }
        // What the migration made of CRM projects: the chats still have them in project_id.
        if ($this->column(self::CHAT, 'ai_project_id') !== null) {
            $this->execute('UPDATE ' . self::CHAT . ' SET ai_project_id = site_id WHERE ai_project_id <> site_id');
        }
        foreach ([self::LINK, self::MEMBER] as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $this->dropTable($table);
            }
        }
        // Rows of new numbers and rows that say nothing (the former scheme wrote a row only with rules or a term).
        $this->execute('DELETE FROM ' . self::PROJECT . " WHERE id <> site_id OR (revision = 0 AND instructions = '' AND skills = '' AND run_minutes IS NULL)");
        foreach (self::TABLES as $table => [, $indexes]) {
            if ($this->db->getTableSchema($table, true) === null) {
                continue;
            }
            foreach ($indexes as $name => [$columns, , $unique]) {
                $this->index($table, $name, $columns, $unique);
            }
            if ($this->column($table, 'ai_project_id') !== null) {
                $this->dropColumn($table, 'ai_project_id');
            }
        }
        $this->dropIndexIfExists(self::CHAT, 'ai_chat_ai_project');
        foreach (['move_project_id', 'ai_project_id'] as $column) {
            if ($this->column(self::CHAT, $column) !== null) {
                $this->dropColumn(self::CHAT, $column);
            }
        }
        $this->dropIndexIfExists(self::PROJECT, 'ai_project_source');
        $this->dropIndexIfExists(self::PROJECT, 'ai_project_site');
        foreach (['source_key', 'created_at', 'state_at', 'state', 'account_id', 'owner_id', 'description', 'name', 'kind'] as $column) {
            if ($this->column(self::PROJECT, $column) !== null) {
                $this->dropColumn(self::PROJECT, $column);
            }
        }
        $this->execute('ALTER TABLE ' . self::PROJECT . ' DROP PRIMARY KEY, DROP COLUMN `id`, ADD PRIMARY KEY (`site_id`)');
        return true;
    }

    /** The project of every site that has something of SkeekS AI, with its former number. */
    private function sites(): void
    {
        $sites = (new Query())->from(self::PROJECT)->where(['kind' => null])->select('site_id')->column($this->db);
        foreach (array_merge([self::CHAT], array_keys(self::TABLES)) as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $sites = array_merge($sites, (new Query())->from($table)->where(['ai_project_id' => null])->andWhere(['not', ['site_id' => null]])
                    ->select('site_id')->distinct()->column($this->db));
            }
        }
        foreach (array_unique(array_map('intval', $sites)) as $site) {
            if ($site <= 0) {
                continue;
            }
            $row = (new Query())->from(self::PROJECT)->where(['id' => $site])->one($this->db);
            if ($row && $row['kind'] !== null) {
                continue;
            }
            $kind = $this->hasContent($site, $row ?: []) ? 'project' : 'common';
            $name = trim((string)(new Query())->from('{{%cms_site}}')->where(['id' => $site])->select('name')->scalar($this->db));
            $name = $name !== '' ? mb_substr($name, 0, 120) : 'Сайт №' . $site;
            if (!$row) {
                $this->insert(self::PROJECT, ['id' => $site, 'site_id' => $site, 'instructions' => '', 'skills' => '', 'revision' => 0]);
            }
            if ($kind === 'project') {
                $this->execute('INSERT IGNORE INTO ' . self::MEMBER . ' (ai_project_id, user_id, role, created_at) SELECT DISTINCT :p, owner_id, :r, :t FROM '
                    . self::CHAT . ' WHERE site_id = :s', [':p' => $site, ':r' => 'member', ':t' => time(), ':s' => $site]);
            }
            // The kind goes last: an interrupted run decides this site again.
            $this->update(self::PROJECT, ['kind' => $kind, 'name' => $name, 'created_at' => time()], ['id' => $site]);
        }
    }

    /** Rules, skills or files of the site's project: in the pointer or waiting in the trash. */
    private function hasContent(int $site, array $row): bool
    {
        if (trim((string)($row['instructions'] ?? '')) !== '' || trim((string)($row['skills'] ?? '')) !== '') {
            return true;
        }
        return (new Query())->from('{{%cms_ai_workspace_file}}')->where(['site_id' => $site])->andWhere(['<>', 'path', '.gitignore'])->exists($this->db)
            || (new Query())->from('{{%cms_ai_workspace_trash}}')->where(['site_id' => $site, 'state' => 'trashed'])->exists($this->db);
    }

    /** New projects are numbered from the next million above every number the executor may know. */
    private function numbers(): void
    {
        $max = (int)(new Query())->from('{{%cms_site}}')->max('id', $this->db);
        foreach (array_merge([self::PROJECT, self::CHAT], array_keys(self::TABLES)) as $table) {
            if ($this->db->getTableSchema($table, true) !== null) {
                $max = max($max, (int)(new Query())->from($table)->max('site_id', $this->db));
            }
        }
        $first = max(self::FIRST, (intdiv($max, self::FIRST) + 1) * self::FIRST);
        if ((int)(new Query())->from(self::PROJECT)->max('id', $this->db) < $first) {
            $this->execute('ALTER TABLE ' . self::PROJECT . ' AUTO_INCREMENT = ' . $first);
        }
    }

    /** A CRM project chosen in chats → a project of the same name, its members — the owners of those chats. */
    private function crmProjects(): void
    {
        $rows = (new Query())->from(['c' => self::CHAT])->innerJoin(['p' => '{{%cms_project}}'], 'p.id = c.project_id')
            ->where(['c.ai_project_id' => null])->select(['c.id', 'c.site_id', 'c.owner_id', 'c.project_id', 'p.name', 'c.workspace_state'])
            ->orderBy(['c.id' => SORT_ASC])->all($this->db);
        foreach ($rows as $chat) {
            $key = 'cms_project:' . (int)$chat['project_id'] . ':site:' . (int)$chat['site_id'];
            $id = (new Query())->from(self::PROJECT)->where(['source_key' => $key])->select('id')->scalar($this->db);
            if (!$id) {
                $name = trim((string)$chat['name']);
                $this->insert(self::PROJECT, ['site_id' => (int)$chat['site_id'], 'kind' => 'project', 'name' => $name !== '' ? mb_substr($name, 0, 120) : 'Проект CRM №' . (int)$chat['project_id'],
                    'owner_id' => (int)$chat['owner_id'], 'source_key' => $key, 'created_at' => time(), 'instructions' => '', 'skills' => '', 'revision' => 0]);
                $id = $this->db->getLastInsertID();
            }
            $this->execute('INSERT IGNORE INTO ' . self::LINK . ' (ai_project_id, kind, record_id, created_at) VALUES (:p, :k, :r, :t)',
                [':p' => (int)$id, ':k' => 'cms_project', ':r' => (int)$chat['project_id'], ':t' => time()]);
            $this->execute('INSERT IGNORE INTO ' . self::MEMBER . ' (ai_project_id, user_id, role, created_at) VALUES (:p, :u, :r, :t)',
                [':p' => (int)$id, ':u' => (int)$chat['owner_id'], ':r' => 'member', ':t' => time()]);
            // Files at the executor (a draft, attachments) are moved later; a chat whose files are in the trash stays with them.
            $removed = $chat['workspace_state'] === 'removed';
            $this->update(self::CHAT, $removed ? ['ai_project_id' => (int)$chat['site_id']]
                : ($this->atExecutor((int)$chat['id']) ? ['ai_project_id' => (int)$chat['site_id'], 'move_project_id' => (int)$id] : ['ai_project_id' => (int)$id]),
                ['id' => (int)$chat['id'], 'ai_project_id' => null]);
        }
    }

    /** The executor may hold something of the chat: a run reached it or is on its way, or an attachment was stored. */
    private function atExecutor(int $chat): bool
    {
        return (new Query())->from('{{%cms_ai_run}}')->where(['chat_id' => $chat])
                ->andWhere(['or', ['>', 'deliveries', 0], ['status' => ['queued', 'running']]])->exists($this->db)
            || (new Query())->from(['a' => '{{%cms_ai_attachment}}'])->innerJoin(['m' => '{{%cms_ai_chat_message}}'], 'm.id = a.message_id')
                ->where(['m.chat_id' => $chat])->andWhere(['not', ['a.store_key' => null]])->exists($this->db);
    }

    /** What the former scheme (a project is a site) cannot hold; null — the down loses nothing. */
    private function irreversible(): ?string
    {
        $made = ['like', 'source_key', 'cms_project:%', false];
        $has = fn(string $column): bool => $this->column(self::PROJECT, $column) !== null;
        if (!$has('kind') || !$has('source_key') || !$has('state') || !$has('account_id') || !$has('description')) {
            return null; // an interrupted down: the check has passed already
        }
        if ((new Query())->from(self::PROJECT)->where(['kind' => 'project'])->andWhere(new Expression('id <> site_id'))
            ->andWhere(['or', ['source_key' => null], ['not', $made]])->exists($this->db)) {
            return 'есть проекты SkeekS AI, созданные сотрудниками';
        }
        if ((new Query())->from(self::PROJECT)->where(['or', ['<>', 'state', 'active'], ['not', ['account_id' => null]], ['and', ['not', ['description' => null]], ['<>', 'description', '']]])->exists($this->db)
            || (new Query())->from(self::PROJECT)->where(new Expression('id <> site_id'))->andWhere(['or', ['>', 'revision', 0], ['not', ['run_minutes' => null]]])->exists($this->db)) {
            return 'у проектов SkeekS AI изменены описание, услуга, правила или состояние';
        }
        if ($this->db->getTableSchema(self::MEMBER, true) !== null && (new Query())->from(self::MEMBER)->where(['not', ['added_by' => null]])->exists($this->db)) {
            return 'в проекты SkeekS AI добавлены участники';
        }
        if ($this->db->getTableSchema(self::LINK, true) !== null && (new Query())->from(self::LINK)->where(['not', ['created_by' => null]])->exists($this->db)) {
            return 'у проектов SkeekS AI есть связи с записями CRM';
        }
        if ($this->column(self::CHAT, 'ai_project_id') !== null) {
            foreach ((new Query())->from(self::CHAT)->where(new Expression('ai_project_id <> site_id'))->select('id')->column($this->db) as $chat) {
                if ($this->atExecutor((int)$chat)) {
                    return 'файлы чатов уже лежат в новых проектах (чат №' . $chat . ')';
                }
            }
        }
        foreach (array_keys(self::TABLES) as $table) {
            if ($table !== '{{%cms_ai_unit_entry}}' && $this->db->getTableSchema($table, true) !== null && $this->column($table, 'ai_project_id') !== null
                && (new Query())->from($table)->where(new Expression('ai_project_id <> site_id'))->exists($this->db)) {
                return 'у новых проектов SkeekS AI есть файлы или записи';
            }
        }
        return null;
    }

    // ---------- schema helpers: every step only when it is missing ----------

    private function column(string $table, string $name): ?\yii\db\ColumnSchema
    {
        return $this->db->getTableSchema($table, true)?->getColumn($name);
    }

    private function isKey(string $table, string $column): bool
    {
        return $this->db->getTableSchema($table, true)->primaryKey === [$column];
    }

    private function required(string $table, string $column, $type): void
    {
        if ($this->column($table, $column)->allowNull) {
            $this->alterColumn($table, $column, $type);
        }
    }

    /** The index with exactly these columns: an index of the same name on others is replaced. */
    private function index(string $table, string $name, array $columns, bool $unique): void
    {
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                if ($index->columnNames === $columns) {
                    return;
                }
                $this->dropIndex($name, $table);
            }
        }
        $this->createIndex($name, $table, $columns, $unique);
    }

    private function dropIndexIfExists(string $table, string $name): void
    {
        foreach ($this->db->getSchema()->getTableIndexes($table, true) as $index) {
            if ($index->name === $name) {
                $this->dropIndex($name, $table);
            }
        }
    }

    private function foreignKey(string $name, string $table): void
    {
        if (!isset($this->db->getTableSchema($table, true)->foreignKeys[$name])) {
            $this->addForeignKey($name, $table, 'ai_project_id', self::PROJECT, 'id', 'CASCADE');
        }
    }
}
