<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\models\CmsLead;
use skeeks\cms\models\CmsStorageFile;
use Yii;
use yii\db\Query;
use yii\web\BadRequestHttpException;
use yii\web\ConflictHttpException;
use yii\web\HttpException;
use yii\web\NotFoundHttpException;
use yii\web\TooManyRequestsHttpException;

/**
 * Files of a guest beside his talk (docs/site-talk.md, «Файлы»): a logo, photos, a price list, shots of sites he likes. They live as the talk does — a day, encrypted with
 * its key, in a folder no address leads to, — and end with it: erased, sent or a day old. Sent, they are in the feed of the deal, and from there in the project of the site
 * (SiteOrders). What a file is, SiteTalkPaper tells by its contents.
 *
 * The assistant is given the text of documents, contacts in it are marks as in the words of the person, and the names of pictures: it does not see them and asks.
 *
 *     'cmsAi' => ['client' => ['siteTalk' => ['files' => 10, 'fileSize' => 10, 'filesPerVisitor' => 40, 'filesPerDay' => 500, 'filesRoom' => 2048, 'filesFree' => 3072, 'filesDir' => '@frontend/runtime/cms-ai-site-talk']]]
 *
 * of one talk (0 — none at all), megabytes of one, of one address and of all in a day, megabytes of all that are kept, megabytes the disk must still have.
 */
final class SiteTalkFiles
{
    public const TABLE = '{{%cms_ai_site_talk_file}}';
    private const DEFAULTS = ['files' => 10, 'fileSize' => 10, 'filesPerVisitor' => 40, 'filesPerDay' => 500, 'filesRoom' => 2048, 'filesFree' => 3072];
    private const DIR = '@frontend/runtime/cms-ai-site-talk';
    private const LOCK = 'cms-ai-site-talk-file';
    private const SEAL = 'cms-ai-site-talk-file';
    /** What a file is for => its title for people. The first ones are of pictures, the assistant may only choose of these. */
    public const FOR = ['logo' => 'Логотип', 'photo' => 'Свои фото', 'work' => 'Фото работ', 'sample' => 'Сайты, которые нравятся', 'price' => 'Прайс', 'other' => 'Другие файлы'];
    /** Letters of all documents of one talk for the assistant, the last ones first. */
    private const TEXTS = 24000;

    public static function installed(): bool
    {
        static $is = null;
        return $is ??= Yii::$app->db->getTableSchema(self::TABLE) !== null;
    }

    private static function setting(string $name): int
    {
        $value = Clients::params()['siteTalk'][$name] ?? null;
        return is_numeric($value) ? max(0, (int)$value) : self::DEFAULTS[$name];
    }

    /** What the page may offer; null — files are not taken here. */
    public static function limits(): ?array
    {
        return self::installed() && self::setting('files') > 0 ? ['max' => self::setting('files'), 'size' => self::setting('fileSize') * 1048576] : null;
    }

    private static function dir(): string
    {
        return rtrim((string)Yii::getAlias((string)(Clients::params()['siteTalk']['filesDir'] ?? self::DIR)), '/\\');
    }

    // ---------- in and out ----------

    /** Takes one file into the talk. $row — of the talk, $path — where the upload lies now. @return int its number in the talk */
    public static function add(array $row, string $key, string $name, string $path): int
    {
        $limits = self::limits() ?? throw new NotFoundHttpException('Файлы здесь не принимаются.');
        if ((int)filesize($path) > $limits['size']) {
            throw new HttpException(413, 'Файл больше ' . self::setting('fileSize') . ' МБ. Уменьшите его или пришлите нам позже.');
        }
        self::check($row);
        $paper = SiteTalkPaper::take($path);
        $name = self::name($name, $paper['ext']);
        $bytes = Yii::$app->security->encryptByKey($paper['bytes'], $key, self::SEAL);
        $data = base64_encode(Yii::$app->security->encryptByKey(SiteTalkRules::json(['name' => $name, 'ext' => $paper['ext'], 'kind' => $paper['kind'], 'size' => strlen($paper['bytes']), 'text' => $paper['text']]), $key, self::SEAL));
        $db = Yii::$app->db;
        if (!(int)$db->createCommand('SELECT GET_LOCK(:n, 10)', [':n' => self::LOCK])->queryScalar()) {
            throw new HttpException(503, 'Сейчас загружается много файлов. Повторите через несколько секунд.');
        }
        try {
            self::check($row, strlen($bytes));
            $n = 1 + (int)(new Query())->from(self::TABLE)->where(['talk_id' => $row['id']])->max('n');
            // The row first: a file no row tells of would never be removed.
            $file = bin2hex(random_bytes(16));
            $db->createCommand()->insert(self::TABLE, ['talk_id' => $row['id'], 'n' => $n, 'visitor' => $row['visitor'], 'file' => $file, 'size' => strlen($bytes), 'data' => $data, 'until' => (int)$row['created_at'] + SiteTalk::KEEP, 'created_at' => time()])->execute();
        } finally {
            $db->createCommand('SELECT RELEASE_LOCK(:n)', [':n' => self::LOCK])->queryScalar();
        }
        $written = @file_put_contents(self::dir() . '/' . $file, $bytes);
        @chmod(self::dir() . '/' . $file, 0660);
        if ($written !== strlen($bytes)) {
            self::wipe(['talk_id' => $row['id'], 'n' => $n]);
            Yii::error('SkeekS Сайт: файл гостя не записан, проверьте папку и место на диске.', self::class);
            throw new HttpException(503, 'Файл сейчас не сохранить. Расскажите о нём словами, а пришлёте нам позже.');
        }
        if (!(new Query())->from(SiteTalk::TABLE)->where(['id' => $row['id'], 'state' => 'talk'])->exists()) {
            // Erased or sent while the file was coming.
            self::wipe(['talk_id' => $row['id'], 'n' => $n]);
            throw new NotFoundHttpException('Разговор не найден.');
        }
        return $n;
    }

    /** Is there a place for one more, $size — of what is about to be written. */
    private static function check(array $row, int $size = 0): void
    {
        $count = static fn(array $where): int => (int)(new Query())->from(self::TABLE)->where($where)->count();
        if ($count(['and', ['talk_id' => $row['id']], ['not', ['file' => null]]]) >= self::setting('files')) {
            throw new BadRequestHttpException('Файлов уже ' . self::setting('files') . ', больше к разговору не приложить. Остальное пришлёте нам позже.');
        }
        $since = ['>', 'created_at', time() - 86400];
        if ($count(['and', ['visitor' => $row['visitor']], $since]) >= self::setting('filesPerVisitor') || $count($since) >= self::setting('filesPerDay')) {
            throw new TooManyRequestsHttpException('На сегодня файлов достаточно. Остальное пришлёте нам позже.');
        }
        $dir = self::dir();
        is_dir($dir) || @mkdir($dir, 0770, true);
        $free = @disk_free_space($dir);
        if (!is_dir($dir) || $free === false || $free - $size < self::setting('filesFree') * 1048576 || (int)(new Query())->from(self::TABLE)->where(['not', ['file' => null]])->sum('size') + $size > self::setting('filesRoom') * 1048576) {
            Yii::warning('SkeekS Сайт: файл гостя не принят, нет места.', self::class);
            throw new HttpException(503, 'Файл сейчас не сохранить. Расскажите о нём словами, а пришлёте нам позже.');
        }
    }

    /** The name of the person with the ending of what it really is. */
    private static function name(string $name, string $ext): string
    {
        $name = mb_scrub(basename(str_replace('\\', '/', $name)), 'UTF-8');
        $name = trim((string)preg_replace(['/[\p{C}\/\\\\:*?"<>|\[\]{}]+/u', '/\.[A-Za-z0-9]{1,5}$/', '/\s+/u'], [' ', '', ' '], $name), " .\t");
        return ($name === '' ? 'файл' : mb_substr($name, 0, 80)) . '.' . $ext;
    }

    public static function remove(array $row, $n): void
    {
        is_int($n) && self::wipe(['talk_id' => $row['id'], 'n' => $n]) || throw new NotFoundHttpException('Этого файла уже нет.');
    }

    /** The bytes and what they were are gone, the row is kept for the limits. @return int how many */
    public static function wipe(array $where): int
    {
        $count = 0;
        foreach (self::installed() ? (new Query())->from(self::TABLE)->where($where)->andWhere(['not', ['file' => null]])->all() : [] as $row) {
            $path = self::dir() . '/' . $row['file'];
            if (is_file($path) && !@unlink($path)) {
                // Without the key of the talk nobody reads it; the next sweep tries again.
                Yii::error('SkeekS Сайт: файл гостя не удалён, проверьте права на папку.', self::class);
                continue;
            }
            $count += Yii::$app->db->createCommand()->update(self::TABLE, ['file' => null, 'size' => 0, 'data' => null], ['id' => $row['id']])->execute();
        }
        return $count;
    }

    public static function sweep(): int
    {
        if (!self::installed()) {
            return 0;
        }
        $removed = self::wipe(['<=', 'until', time()]);
        // One nobody tells of any more: a row could be lost with a copy of the base.
        foreach (glob(self::dir() . '/*') ?: [] as $path) {
            preg_match('/^[0-9a-f]{32}$/D', basename($path)) && (int)@filemtime($path) < time() - SiteTalk::KEEP - 3600 && @unlink($path);
        }
        Yii::$app->db->createCommand()->delete(self::TABLE, ['and', ['file' => null], ['<=', 'created_at', time() - 86400]])->execute();
        return $removed;
    }

    // ---------- in the talk ----------

    /** What is there: number => {name, ext, kind, size, text, file}. */
    public static function of(array $row, string $key): array
    {
        $files = [];
        foreach (self::installed() ? (new Query())->from(self::TABLE)->where(['talk_id' => $row['id']])->andWhere(['not', ['file' => null]])->orderBy('n')->all() : [] as $one) {
            $data = json_decode((string)Yii::$app->security->decryptByKey((string)base64_decode((string)$one['data']), $key, self::SEAL), true);
            is_array($data) && $files[(int)$one['n']] = $data + ['file' => $one['file']];
        }
        return $files;
    }

    /** Numbers of the files that go with a message: there are such, and none has gone already. @return int[] */
    public static function sent(array $row, string $key, array $talk, $numbers): array
    {
        $numbers = is_array($numbers) ? array_values(array_unique(array_filter($numbers, 'is_int'))) : [];
        return $numbers ? array_values(array_diff(array_intersect($numbers, array_keys(self::of($row, $key))), self::gone($talk))) : [];
    }

    /** @return int[] */
    private static function gone(array $talk): array
    {
        return array_merge([], ...array_map(static fn(array $m): array => $m['files'] ?? [], $talk['messages']));
    }

    /**
     * For the assistant. files — of each message by its place: [{n, name, what, for?, text?}]; words — texts of the documents: what is told in them the person has told.
     * Contacts are marks, new ones are added to those of the talk. @return array{files:array<int,array>,words:string[]}
     */
    public static function forModel(array $files, array &$talk): array
    {
        $told = ['files' => [], 'words' => []];
        $left = self::TEXTS;
        foreach (array_reverse($talk['messages'], true) as $i => $message) {
            foreach ($message['files'] ?? [] as $n) {
                if (!isset($files[$n])) {
                    continue;
                }
                $one = ['n' => $n, 'name' => SiteContacts::hide($files[$n]['name'], $talk['marks']), 'what' => $files[$n]['kind'] === 'image' ? 'картинка' : 'документ'];
                isset($talk['files'][$n]) && $one['for'] = $talk['files'][$n];
                if ($files[$n]['kind'] !== 'image') {
                    $text = SiteContacts::hide(mb_substr((string)$files[$n]['text'], 0, $left), $talk['marks']);
                    $left -= min($left, mb_strlen($text));
                    $one += $text !== '' ? ['text' => $text] : ['note' => 'текст не прочитан, его посмотрит сотрудник'];
                    $text !== '' && array_unshift($told['words'], $text);
                }
                $told['files'][$i][] = $one;
            }
        }
        return $told;
    }

    /** What the person has said of his files, by the answer of the assistant: {"1": "logo"}. @return bool something new */
    public static function label(array &$talk, array &$brief, $said): bool
    {
        $was = $talk['files'] ?? [];
        foreach (is_array($said) ? $said : [] as $n => $for) {
            if (is_string($for) && isset(self::FOR[$for]) && in_array((int)$n, self::gone($talk), true)) {
                $talk['files'][(int)$n] = $for;
            }
        }
        if (array_intersect($talk['files'] ?? [], ['photo', 'work'])) {
            [$brief] = SiteBrief::merge($brief, ['set' => [['field' => 'photos', 'value' => 'own', 'from' => 'said']]]);
        }
        return ($talk['files'] ?? []) !== $was;
    }

    /** What it is for: said by the person, else told by the file itself. */
    private static function for(array $talk, int $n, array $file): string
    {
        return $talk['files'][$n] ?? (preg_match('/лого(?!в)|logo(?!n|u)/ui', $file['name']) && $file['kind'] === 'image' ? 'logo' : (preg_match('/прайс|цен[аы]|price/ui', $file['name']) ? 'price' : 'other'));
    }

    /** For the page: [{n, name, kind, size, for, title, sent, read}]; read — is there a text of the document. */
    public static function view(array $files, array $talk): array
    {
        $gone = self::gone($talk);
        return array_map(static fn(int $n, array $f): array => ['n' => $n, 'name' => $f['name'], 'kind' => $f['kind'], 'size' => $f['size'], 'for' => self::for($talk, $n, $f), 'title' => self::FOR[self::for($talk, $n, $f)], 'sent' => in_array($n, $gone, true), 'read' => $f['kind'] === 'image' || $f['text'] !== null], array_keys($files), $files);
    }

    // ---------- into the deal and the project ----------

    /** Puts them into the storage of the CRM: [{id, name, for}]; a failure leaves nothing there. */
    public static function store(array $row, string $key, array $talk): array
    {
        $given = [];
        try {
            foreach (self::of($row, $key) as $n => $f) {
                $bytes = Yii::$app->security->decryptByKey((string)file_get_contents(self::dir() . '/' . $f['file']), $key, self::SEAL);
                $path = sys_get_temp_dir() . '/' . bin2hex(random_bytes(12)) . '.' . $f['ext'];
                if (!is_string($bytes) || file_put_contents($path, $bytes) !== strlen($bytes)) {
                    throw new \RuntimeException('A file of a talk is not read.');
                }
                try {
                    $stored = Yii::$app->storage->upload($path, ['original_name' => $f['name'], 'name' => $f['name']]);
                } finally {
                    is_file($path) && @unlink($path);
                }
                $given[] = ['id' => (int)$stored->id, 'name' => $f['name'], 'for' => self::for($talk, $n, $f)];
            }
            return $given;
        } catch (\Throwable $e) {
            self::takeBack($given);
            throw $e;
        }
    }

    public static function takeBack(array $given): void
    {
        foreach ($given as $one) {
            try {
                CmsStorageFile::findOne($one['id'])?->delete();
            } catch (\Throwable $e) {
                Yii::error('SkeekS Сайт: файл №' . $one['id'] . ' остался в хранилище без сделки.', self::class);
            }
        }
    }

    /** A record in the feed of the deal with the files. */
    public static function attach(CmsLead $lead, array $given): void
    {
        $log = $lead->addSystemActivity('Файлы из разговора на сайте: ' . \yii\helpers\Html::encode(self::words($given)) . '.');
        $log->fileIds = array_column($given, 'id');
        if (!$log->save()) {
            throw new \RuntimeException('Files are not put to the deal.');
        }
    }

    /** «Логотип: знак.png; Свои фото: 6». */
    public static function words(array $given): string
    {
        $by = [];
        foreach ($given as $one) {
            $by[$one['for']][] = $one['name'];
        }
        return implode('; ', array_map(static fn(string $title, array $names): string => $title . ': ' . (count($names) > 2 ? count($names) : implode(', ', $names)), array_intersect_key(self::FOR, $by), array_values(array_replace(array_intersect_key(self::FOR, $by), $by))));
    }

    /**
     * Files of the deal into the project of its site, the folder materials/. One that is there already is left. What is told of them in the brief is in $brief.
     * @return array<string,string> path => what it is
     */
    public static function toProject(CmsLead $lead, int $project, array &$brief): array
    {
        $paths = [];
        $count = [];
        foreach (is_array($lead->source_data['files'] ?? null) ? array_slice($lead->source_data['files'], 0, 50) : [] as $one) {
            $for = is_string($one['for'] ?? null) && isset(self::FOR[$one['for']]) ? $one['for'] : 'other';
            $file = is_int($one['id'] ?? null) ? CmsStorageFile::findOne($one['id']) : null;
            $source = $file ? (string)$file->getRootSrc() : '';
            if (!$file || !is_file($source)) {
                continue;
            }
            $count[$for] = ($count[$for] ?? 0) + 1;
            // Names of the person stay in the deal: the name of a file is his words too.
            $path = 'materials/' . $for . '-' . $count[$for] . '.' . (preg_replace('/[^a-z0-9]/', '', strtolower((string)$file->extension)) ?: 'bin');
            try {
                Workspace::upload(null, $path, '', '', $project, $source);
            } catch (ConflictHttpException $e) {
                // Put there by the former press.
            }
            $paths[$path] = self::FOR[$for];
            $for === 'logo' && $count[$for] === 1 && [$brief] = SiteBrief::merge($brief, ['set' => [['field' => 'logo', 'value' => 'file', 'from' => 'said'], ['field' => 'logo.file', 'value' => $path, 'from' => 'said']]]);
        }
        return $paths;
    }
}
