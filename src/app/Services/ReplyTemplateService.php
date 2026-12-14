<?php

declare(strict_types=1);

namespace CiInbox\App\Services;

use CiInbox\App\Models\ReplyTemplate;

/**
 * Text templates (Textbausteine) for the composer.
 *
 * Team templates (user_id null) are shared: every user can use, edit and
 * delete them, like a shared document. Personal templates belong to one
 * user; nobody else sees them, admins included.
 *
 * Placeholders such as {vorname} are filled in by the composer, so the
 * stored text stays as written.
 */
class ReplyTemplateService
{
    public const MAX_BODY = 20000;

    /**
     * Team templates and the user's own, team first, then by title.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listFor(int $userId): array
    {
        return ReplyTemplate::query()
            ->where(fn ($q) => $q->whereNull('user_id')->orWhere('user_id', $userId))
            ->orderByRaw('user_id IS NOT NULL')
            ->orderBy('title')
            ->get()
            ->map(fn (ReplyTemplate $t) => $this->present($t))
            ->all();
    }

    /**
     * Template the user may see and change, or null (caller answers 404).
     */
    public function find(int $id, int $userId): ?ReplyTemplate
    {
        $template = ReplyTemplate::find($id);
        if ($template === null || (!$template->isTeam() && $template->user_id !== $userId)) {
            return null;
        }

        return $template;
    }

    /**
     * @param array<string, mixed> $data title, body, scope ('team'|'personal')
     * @throws \InvalidArgumentException
     */
    public function create(array $data, int $userId): ReplyTemplate
    {
        [$title, $body] = $this->validate($data);

        return ReplyTemplate::create([
            'user_id' => ($data['scope'] ?? 'team') === 'personal' ? $userId : null,
            'title' => $title,
            'body' => $body,
            'created_by' => $userId,
            'updated_by' => $userId,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     * @throws \InvalidArgumentException
     */
    public function update(ReplyTemplate $template, array $data, int $userId): ReplyTemplate
    {
        [$title, $body] = $this->validate($data);
        $template->title = $title;
        $template->body = $body;
        if (isset($data['scope'])) {
            $template->user_id = $data['scope'] === 'personal' ? $userId : null;
        }
        $template->updated_by = $userId;
        $template->save();

        return $template;
    }

    public function delete(ReplyTemplate $template): void
    {
        $template->delete();
    }

    /**
     * @return array<string, mixed>
     */
    public function present(ReplyTemplate $t): array
    {
        return [
            'id' => $t->id,
            'title' => $t->title,
            'body' => $t->body,
            'scope' => $t->isTeam() ? 'team' : 'personal',
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: string}
     */
    private function validate(array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        $body = rtrim((string) ($data['body'] ?? ''));
        if ($title === '' || mb_strlen($title) > 120) {
            throw new \InvalidArgumentException('Bitte einen Titel (bis 120 Zeichen) angeben.');
        }
        if (trim($body) === '' || mb_strlen($body) > self::MAX_BODY) {
            throw new \InvalidArgumentException('Bitte einen Text (bis 20.000 Zeichen) angeben.');
        }

        return [$title, $body];
    }
}
