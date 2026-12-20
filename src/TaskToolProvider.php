<?php

declare(strict_types=1);

namespace skeeks\cms\ai\service;

use skeeks\cms\mcp\tools\CallbackTool;
use skeeks\cms\mcp\tools\McpToolProviderInterface;

/**
 * Tools of the SkeekS AI service for its executor (REST with the run's token of the employee).
 * Absent while SkeekS AI is off; each tool requires AiAccess::PERMISSION (cmsMcp.toolPermissions
 * in the package config). The site panel package adds its own tools (project files, drafts).
 */
final class TaskToolProvider implements McpToolProviderInterface
{
    public const TOOLS = ['cms_ai_current_user_get', 'cms_ai_task_create'];

    public function getTools(): array
    {
        if (!AiAccess::configured()) {
            return [];
        }
        $profile = new CallbackTool([
            'name' => 'cms_ai_current_user_get',
            'description' => 'Имя и ID текущего пользователя CRM по OAuth.',
            'requiredScope' => 'cms.user.read',
            'inputSchema' => ['type' => 'object', 'properties' => (object)[], 'additionalProperties' => false],
            'callback' => static function (): array {
                $user = \Yii::$app->user->identity;
                return ['id' => (int)$user->id, 'name' => (string)$user->displayName];
            },
        ]);
        return [$profile, new CallbackTool([
            'name' => 'cms_ai_task_create',
            'description' => 'Создаёт одну задачу по подтверждённому поручению SkeekS AI. Задача привязывается к компании (company_id) или к услуге (service_id, тогда company_id — её компания): хотя бы одно из них больше нуля, без них задача не создаётся — сначала найди компанию. Повтор ключа с теми же данными возвращает ту же задачу.',
            'requiredScope' => 'cms.task.write',
            'callback' => [new TaskCreation(), 'create'],
            'inputSchema' => [
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['request_key', 'title', 'company_id', 'service_id'],
                'properties' => [
                    'request_key' => ['type' => 'string', 'pattern' => '^[a-f0-9]{32}$'],
                    'title' => ['type' => 'string'],
                    'description' => ['type' => 'string'],
                    'company_id' => ['type' => 'integer', 'minimum' => 0],
                    'service_id' => ['type' => 'integer', 'minimum' => 0],
                ],
            ],
        ])];
    }
}
