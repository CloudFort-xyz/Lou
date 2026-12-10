<?php

declare(strict_types=1);

namespace Lou\Plugin\Forms;

use Lou\Http\Response;
use Lou\LouException;
use Lou\Plugin\AdminContext;

/** The Forms plugin's admin pages: submissions (list, one, CSV export, read state, delete) and newsletter subscribers. */
final class AdminPages
{
    public function __construct(private readonly AdminContext $a)
    {
    }

    public function rGetSubmissions(): Response
    {
        $form = (string) ($this->a->req->query['form'] ?? '');
        $unread = ($this->a->req->query['unread'] ?? '') === '1';
        [$where, $params] = $this->submissionFilter($form, $unread);
        $rows = $this->a->db->run("SELECT id, form, lang, status, created_at, data, read_at FROM submissions $where ORDER BY id DESC LIMIT 200", $params)->fetchAll();
        $forms = $this->a->db->run('SELECT form, COUNT(*) AS n, SUM(read_at IS NULL) AS unread FROM submissions GROUP BY form ORDER BY form')->fetchAll();
        [$unreadWhere, $unreadParams] = $this->submissionFilter($form, true);
        return $this->a->page($this->a->tr('Forms'), 'submissions', [
            'rows' => $rows, 'forms' => $forms, 'form' => $form, 'unreadOnly' => $unread,
            // what "Mark all as read" would clear: the unread ones in the current form filter
            'unreadHere' => (int) $this->a->db->run("SELECT COUNT(*) FROM submissions $unreadWhere", $unreadParams)->fetchColumn(),
            'back' => $this->submissionsBack($form, $unread),
        ]);
    }

    /** @return array{string, list<string>} a WHERE clause (or '') and its values for the Submissions list filters */
    private function submissionFilter(string $form, bool $unread): array
    {
        $where = array_filter([$form !== '' ? 'form = ?' : '', $unread ? 'read_at IS NULL' : '']);
        return [$where ? 'WHERE ' . implode(' AND ', $where) : '', $form !== '' ? [$form] : []];
    }

    /** The Submissions list's query string with these filters, e.g. "submissions&form=contact&unread=1". */
    private function submissionsBack(string $form, bool $unread): string
    {
        return 'submissions' . ($form !== '' ? '&form=' . rawurlencode($form) : '') . ($unread ? '&unread=1' : '');
    }

    /** Mark one submission read or unread. Read state is shared: whoever opens it first marks it read for everyone. */
    public function rPostSubmissionRead(): Response
    {
        $id = (int) $this->a->req->input('id');
        $read = $this->a->req->input('read') === '1';
        $read
            ? $this->a->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [gmdate('c', $this->a->time()), $this->a->user(), $id])
            : $this->a->db->run('UPDATE submissions SET read_at = NULL, read_by = NULL WHERE id = ?', [$id]);
        $back = $this->safeSubmissionsBack();
        return $this->a->done($back, $read ? $this->a->tr('Marked as read.') : $this->a->tr('Marked as unread.'));
    }

    /** "Mark all as read": every unread submission, or only those of the form the list is filtered to. */
    public function rPostSubmissionsReadAll(): Response
    {
        $form = (string) $this->a->req->input('form');
        [$where, $params] = $this->submissionFilter($form, true);
        $n = $this->a->db->run("UPDATE submissions SET read_at = ?, read_by = ? $where", [gmdate('c', $this->a->time()), $this->a->user(), ...$params])->rowCount();
        $this->a->db->audit('admin', 'submissions-read-all', $form !== '' ? $form : null, $this->a->user());
        return $this->a->done($this->safeSubmissionsBack(), $this->a->tr('{n} submission marked as read.|{n} submissions marked as read.', ['n' => $n]));
    }

    /** Where to go back after marking: the list with the filters it had, never anywhere else. */
    private function safeSubmissionsBack(): string
    {
        $back = (string) $this->a->req->input('back');
        return preg_match('/^submissions(&form=[A-Za-z0-9_%.-]*)?(&unread=1)?$/', $back) ? $back : 'submissions';
    }

    public function rGetSubmission(): Response
    {
        $row = $this->a->db->run('SELECT * FROM submissions WHERE id = ?', [(int) ($this->a->req->query['id'] ?? 0)])->fetch()
            ?: throw new LouException($this->a->tr('Submission not found'));
        // opening it marks it read (once: the first reader is kept)
        if ($row['read_at'] === null) {
            $row['read_at'] = gmdate('c', $this->a->time());
            $row['read_by'] = $this->a->user();
            $this->a->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [$row['read_at'], $row['read_by'], $row['id']]);
        }
        // what other plugins show for it (Form uploads: the files that came with it)
        $extra = [];
        foreach ($this->a->plugin->extensions('forms.submission-view') as $fn) {
            if (is_callable($fn)) {
                $extra[] = (string) $fn($this->a, $row);
            }
        }
        return $this->a->page($this->a->tr('Submission #{id}', ['id' => $row['id']]), 'submission', ['row' => $row, 'extra' => $extra]);
    }

    public function rGetExport(): Response
    {
        $form = (string) ($this->a->req->query['form'] ?? '');
        $name = 'submissions' . ($form !== '' ? '-' . preg_replace('/[^a-z0-9-]/', '', $form) : '') . '-' . gmdate('Ymd') . '.csv';
        return new Response(200, Csv::submissions($this->a->db, $form, true), ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name\""]);
    }

    public function rPostDeleteSubmission(): Response
    {
        $id = (int) $this->a->req->input('id');
        $this->a->db->run('DELETE FROM submissions WHERE id = ?', [$id]);
        foreach ($this->a->plugin->extensions('forms.submission-deleted') as $fn) {
            if (is_callable($fn)) {
                $fn($this->a, $id);
            }
        }
        $this->a->db->audit('admin', 'delete-submission', (string) $id, $this->a->user());
        return $this->a->done('submissions', $this->a->tr('The submission was deleted.'));
    }
}
