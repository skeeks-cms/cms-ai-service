<?php
/**
 * Fixtures of projects for the stand suites. The caller works in a transaction that is rolled back.
 */

declare(strict_types=1);

use skeeks\cms\ai\service\Projects;

/** The former project of a site as an ordinary one with the site's number, whatever the stand has made of it. */
function testSiteProject(int $site, array $fields = []): int
{
    $db = Yii::$app->db;
    $row = $fields + ['kind' => Projects::PROJECT, 'state' => Projects::ACTIVE, 'owner_id' => null, 'account_id' => null];
    if (!$db->createCommand()->update(Projects::TABLE, $row + ['state_at' => time()], ['id' => $site])->execute()) {
        $db->createCommand()->insert(Projects::TABLE, $row + ['id' => $site, 'site_id' => $site, 'name' => 'Сайт ' . $site, 'created_at' => time(),
            'instructions' => '', 'skills' => '', 'revision' => 0])->execute();
    }
    return $site;
}
