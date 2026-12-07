<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Http\Response;
use Lou\LouException;

/**
 * Form submissions and newsletter subscribers.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait SubmissionRoutes
{
    private function rGetSubmissions(): Response
    {
        $form = (string) ($this->req->query['form'] ?? '');
        $unread = ($this->req->query['unread'] ?? '') === '1';
        [$where, $params] = $this->submissionFilter($form, $unread);
        $rows = $this->db->run("SELECT id, form, lang, status, created_at, data, read_at FROM submissions $where ORDER BY id DESC LIMIT 200", $params)->fetchAll();
        $forms = $this->db->run('SELECT form, COUNT(*) AS n, SUM(read_at IS NULL) AS unread FROM submissions GROUP BY form ORDER BY form')->fetchAll();
        [$unreadWhere, $unreadParams] = $this->submissionFilter($form, true);
        return $this->page($this->tr('Forms'), 'submissions', [
            'rows' => $rows, 'forms' => $forms, 'form' => $form, 'unreadOnly' => $unread,
            // what "Mark all as read" would clear: the unread ones in the current form filter
            'unreadHere' => (int) $this->db->run("SELECT COUNT(*) FROM submissions $unreadWhere", $unreadParams)->fetchColumn(),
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
    private function rPostSubmissionRead(): Response
    {
        $id = (int) $this->req->input('id');
        $read = $this->req->input('read') === '1';
        $read
            ? $this->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [gmdate('c', $this->time()), $this->user(), $id])
            : $this->db->run('UPDATE submissions SET read_at = NULL, read_by = NULL WHERE id = ?', [$id]);
        $back = $this->safeSubmissionsBack();
        return $this->done($back, $read ? $this->tr('Marked as read.') : $this->tr('Marked as unread.'));
    }

    /** "Mark all as read": every unread submission, or only those of the form the list is filtered to. */
    private function rPostSubmissionsReadAll(): Response
    {
        $form = (string) $this->req->input('form');
        [$where, $params] = $this->submissionFilter($form, true);
        $n = $this->db->run("UPDATE submissions SET read_at = ?, read_by = ? $where", [gmdate('c', $this->time()), $this->user(), ...$params])->rowCount();
        $this->db->audit('admin', 'submissions-read-all', $form !== '' ? $form : null, $this->user());
        return $this->done($this->safeSubmissionsBack(), $this->tr('{n} submission marked as read.|{n} submissions marked as read.', ['n' => $n]));
    }

    /** Where to go back after marking: the list with the filters it had, never anywhere else. */
    private function safeSubmissionsBack(): string
    {
        $back = (string) $this->req->input('back');
        return preg_match('/^submissions(&form=[A-Za-z0-9_%.-]*)?(&unread=1)?$/', $back) ? $back : 'submissions';
    }

    private function rGetSubmission(): Response
    {
        $row = $this->db->run('SELECT * FROM submissions WHERE id = ?', [(int) ($this->req->query['id'] ?? 0)])->fetch()
            ?: throw new LouException($this->tr('Submission not found'));
        // opening it marks it read (once: the first reader is kept)
        if ($row['read_at'] === null) {
            $row['read_at'] = gmdate('c', $this->time());
            $row['read_by'] = $this->user();
            $this->db->run('UPDATE submissions SET read_at = ?, read_by = ? WHERE id = ? AND read_at IS NULL', [$row['read_at'], $row['read_by'], $row['id']]);
        }
        return $this->page($this->tr('Submission #{id}', ['id' => $row['id']]), 'submission', ['row' => $row]);
    }

    private function rGetExport(): Response
    {
        $form = (string) ($this->req->query['form'] ?? '');
        $rows = $this->db->run('SELECT id, form, lang, status, created_at, data FROM submissions' . ($form !== '' ? ' WHERE form = ?' : '') . ' ORDER BY id', $form !== '' ? [$form] : [])->fetchAll();
        $keys = [];
        foreach ($rows as $r) {
            $keys += array_flip(array_keys(json_decode($r['data'], true) ?: []));
        }
        $keys = array_keys($keys);
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, "\xEF\xBB\xBF"); // BOM so Excel reads UTF-8
        fputcsv($fh, ['id', 'form', 'lang', 'status', 'created_at', ...$keys], ',', '"', '');
        foreach ($rows as $r) {
            $d = json_decode($r['data'], true) ?: [];
            $cells = array_map(fn ($k) => preg_match('/^[=+\-@\t\r]/', (string) ($d[$k] ?? '')) ? "'" . $d[$k] : (string) ($d[$k] ?? ''), $keys);
            fputcsv($fh, [$r['id'], $r['form'], $r['lang'], $r['status'], $r['created_at'], ...$cells], ',', '"', '');
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        $name = 'submissions' . ($form !== '' ? '-' . preg_replace('/[^a-z0-9-]/', '', $form) : '') . '-' . gmdate('Ymd') . '.csv';
        return new Response(200, $csv, ['Content-Type' => 'text/csv; charset=utf-8', 'Content-Disposition' => "attachment; filename=\"$name\""]);
    }

    private function rPostDeleteSubmission(): Response
    {
        $id = (int) $this->req->input('id');
        $this->db->run('DELETE FROM submissions WHERE id = ?', [$id]);
        $this->db->audit('admin', 'delete-submission', (string) $id, $this->user());
        return $this->done('submissions', $this->tr('The submission was deleted.'));
    }

    private function rGetSubscribers(): Response
    {
        $rows = $this->db->run('SELECT * FROM subscribers ORDER BY id DESC LIMIT 500')->fetchAll();
        return $this->page($this->tr('Subscribers'), 'subscribers', ['rows' => $rows]);
    }
}
