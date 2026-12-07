<?php

declare(strict_types=1);

namespace Lou\Admin\Routes;

use Lou\Admin\FileUpload;
use Lou\Admin\MediaLibrary;
use Lou\Admin\Previews;
use Lou\Build\CustomCss;
use Lou\Content\ChangeList;
use Lou\Content\History;
use Lou\Http\Response;
use Lou\LouException;

/**
 * Media (SPEC 8): the library, uploads, replacing, cropping, folders and clean-up.
 *
 * Part of AdminApp (`use`d there): routes and their helpers only, sharing AdminApp's state and helpers
 * ($this->req, $this->app, $this->page(), $this->tr() …). Routes are declared in AdminApp::ROUTES.
 */
trait MediaRoutes
{
    /** Media: every uploaded file (and the theme's images), by type and folder, with how often each is used. */
    private function rGetMedia(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $q = $this->req->query;
        $type = (string) ($q['type'] ?? '');
        $type = in_array($type, [...MediaLibrary::TYPES, ':unused'], true) ? $type : '';
        $folder = (string) ($q['folder'] ?? '');
        $folders = $lib->folders();
        if (!in_array($folder, ['', ':theme', ':none', ...$folders], true)) {
            $folder = '';
        }
        $sort = in_array($q['sort'] ?? '', ['new', 'old', 'name', 'size'], true) ? (string) $q['sort'] : 'new';
        $all = $lib->withUsage($lib->items());
        $inFolder = $lib->filter($all, '', $folder, '', $sort);
        $items = $lib->filter($inFolder, $type, $folder, (string) ($q['q'] ?? ''), $sort);
        return $this->page($this->tr('Media'), 'media', [
            'items'        => $items,
            'counts'       => MediaLibrary::counts($inFolder),
            'unused'       => count(array_filter($inFolder, fn ($i) => $i['uses'] === 0)),
            'unusedUploads' => count(array_filter($all, fn ($i) => $i['uses'] === 0 && !$i['theme'])),
            'total'        => count($inFolder),
            'folders'      => $folders,
            'folderCounts' => $lib->folderCounts($all),
            'uploadCount'  => count(array_filter($all, fn ($i) => !$i['theme'])),
            'looseCount'   => count(array_filter($all, fn ($i) => !$i['theme'] && $i['folder'] === '')),
            'themeCount'   => count(array_filter($all, fn ($i) => $i['theme'])),
            'type'         => $type,
            'folder'       => $folder,
            'sort'         => $sort,
            'q'            => (string) ($q['q'] ?? ''),
            'view'         => ($q['view'] ?? '') === 'list' ? 'list' : 'grid',
            'maxUpload'    => (string) ini_get('upload_max_filesize'),
            'accept'       => $this->mediaAccept(),
        ]);
    }

    /** One file: preview, address, size, where it is used, and replace, move or delete it. */
    private function rGetMediaItem(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $item = $lib->item((string) ($this->req->query['src'] ?? ''));
        if ($item === null) {
            throw new LouException($this->tr('No such file'));
        }
        return $this->page($item['name'], 'media-item', [
            'item'    => $item,
            'uses'    => $this->mediaUses($lib->usage($item['src'])),
            'folders' => $lib->folders(),
            'live'    => is_file($this->app->siteDir . $item['src']),
            'liveUrl' => rtrim($this->app->siteUrl($this->req), '/') . $item['src'],
            'accept'  => $item['type'] === 'image' ? 'image/jpeg,image/png,image/webp,image/gif' : '.' . $item['ext'],
            'maxUpload' => (string) ini_get('upload_max_filesize'),
        ]);
    }

    /**
     * The file itself, from this person's draft (thumbnails and previews of files that aren't live yet).
     * Only files of the library, with a fixed type per extension, never sniffed; anything but images, video,
     * audio and PDFs is a download.
     */
    private function rGetMediaFile(): Response
    {
        $lib = $this->media();
        $item = $lib->item((string) ($this->req->query['src'] ?? ''));
        if ($item === null) {
            return Response::html(404, 'Not found');
        }
        if ($item['size'] > self::MEDIA_FILE_MAX) {
            return Response::html(413, 'Too large to show here');
        }
        $mime = MediaLibrary::mimeOf($item['src']);
        $inline = in_array($item['type'], ['image', 'video', 'audio', 'pdf'], true) && $item['ext'] !== 'svg';
        return new Response(200, (string) file_get_contents($lib->path($item['src'])), [
            'Content-Type'            => $item['ext'] === 'svg' ? 'application/octet-stream' : $mime,
            'Content-Disposition'     => ($inline ? 'inline' : 'attachment') . '; filename="' . $item['name'] . '"',
            'X-Content-Type-Options'  => 'nosniff',
            // Chrome's PDF viewer doesn't run in a sandbox; a PDF can't run the admin's scripts either way
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; media-src 'self'" . ($item['type'] === 'pdf' ? '' : '; sandbox'),
            'Cache-Control'           => 'private, max-age=60',
        ]);
    }

    /**
     * For pickers (editor image dialog, field forms): the library's files of one kind as JSON.
     * type: image (also for galleries), video, file (anything but images), any.
     */
    private function rGetMediaList(): Response
    {
        $lib = $this->media();
        $kind = (string) ($this->req->query['type'] ?? 'any');
        $items = array_values(array_filter($lib->filter($lib->items(), '', ($this->req->query['folder'] ?? '') === ':theme' ? ':theme' : ''),
            fn (array $i): bool => match ($kind) {
                'image' => $i['type'] === 'image' && $i['ext'] !== 'svg',
                'video' => $i['type'] === 'video',
                'file'  => $i['type'] !== 'image',
                default => true,
            }));
        $self = $this->self();
        return Response::json(200, ['ok' => true, 'folders' => $lib->folders(), 'items' => array_map(fn (array $i): array => [
            'src' => $i['src'], 'name' => $i['name'], 'type' => $i['type'], 'ext' => $i['ext'], 'size' => $i['size'],
            'folder' => $i['folder'], 'width' => $i['width'], 'height' => $i['height'],
            'thumb' => $i['type'] === 'image' && $i['ext'] !== 'svg' ? $self . '?r=media-file&src=' . rawurlencode($i['src']) : null,
        ], $items)]);
    }

    /** Upload one or more files into the draft (images are resized and re-encoded, other files kept as they are). */
    private function rPostMediaUpload(): Response
    {
        $files = $this->uploadedFiles('files');
        if ($files === []) {
            throw new LouException($this->tr('Choose a file to upload'));
        }
        $folder = $this->req->input('folder');
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $added = [];
        $errors = [];
        foreach ($files as $f) {
            try {
                $added[] = $this->storeUpload($f['tmp_name'], $f['name'], $dir)['src'];
            } catch (LouException $e) {
                $errors[] = $f['name'] . ': ' . $this->trError($e);
            }
        }
        foreach ($added as $src) {
            $lib->added($src, $folder, gmdate('c', $this->time()));
        }
        $this->draft()->touch();
        if (!$this->draft()->hasChanges()) {
            $this->draft()->discard();
        }
        if ($added) {
            $this->db->audit('editor', 'media-upload', implode(', ', $added), $this->user());
        }
        if ($this->req->wantsJson()) {
            return Response::json($added ? 200 : 422, ['ok' => (bool) $added, 'added' => $added, 'errors' => $errors,
                'message' => $errors ? implode("\n", $errors) : $this->tr('Uploaded.')]);
        }
        $msg = $added ? $this->tr('Uploaded {n} file to your draft. Use it on a page, then submit it on the Review page.|Uploaded {n} files to your draft. Use them on a page, then submit them on the Review page.', ['n' => count($added)]) : '';
        if ($errors) {
            $msg = trim($msg . ' ' . $this->tr('Not uploaded:') . ' ' . implode('; ', $errors));
        }
        return $this->doneAt('r=media' . ($folder !== '' ? '&folder=' . rawurlencode($folder) : ''), $msg);
    }

    /** Replace a file with a new one at the same address, so every page that uses it shows the new one. */
    private function rPostMediaReplace(): Response
    {
        $files = $this->uploadedFiles('file');
        if ($files === []) {
            throw new LouException($this->tr('Choose a file to upload'));
        }
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $src = $lib->src($this->req->input('src'));
        $r = $this->storeUpload($files[0]['tmp_name'], $files[0]['name'], $dir, $src, $this->cropInput());
        $sized = isset($r['width'], $r['height']) ? $lib->updateDimensions($src, (int) $r['width'], (int) $r['height']) : [];
        $this->draft()->touch();
        $this->db->audit('editor', 'media-replace', $src, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media-item&src=' . rawurlencode($src),
            $this->tr('Replaced in your draft. Its address stays the same, so every page that uses it shows the new file once it is published.')
            . ($sized ? ' ' . $this->tr('The image has a new size, so the pages that use it were updated too.') : ''));
    }

    /**
     * Crop an image of the library: as a new image next to it (the default, nothing else changes), or in place, so its
     * address stays the same and every page that shows it shows the cropped version.
     */
    private function rPostMediaCrop(): Response
    {
        $crop = $this->cropInput();
        if ($crop === null) {
            throw new LouException($this->tr('Draw the part of the picture to keep'));
        }
        $dir = $this->draftDir();
        $lib = new MediaLibrary($dir, $this->app->siteDir);
        $src = $lib->src($this->req->input('src'));
        if (MediaLibrary::typeOf($src) !== 'image' || str_ends_with(strtolower($src), '.svg')) {
            throw new LouException($this->tr('Choose an image from Media'));
        }
        if ($this->req->input('as') === 'replace') {
            $r = $this->images()->process($lib->path($src), basename($src), $dir, $src, $crop);
            $sized = $lib->updateDimensions($src, $r['width'], $r['height']);
            $msg = $this->tr('Cropped in your draft. Its address stays the same, so every page that uses it shows the cropped image once it is published.')
                . ($sized ? ' ' . $this->tr('The image has a new size, so the pages that use it were updated too.') : '');
        } else {
            $r = $this->images()->process($lib->path($src), $this->copyName($src), $dir, null, $crop);
            $item = $lib->item($src);
            $lib->added($r['src'], (string) ($item['folder'] ?? ''), gmdate('c', $this->time()));
            $msg = $this->tr('Saved the cropped part as a new image. The original is unchanged.');
            $src = $r['src'];
        }
        $this->draft()->touch();
        $this->db->audit('editor', 'media-crop', $src, $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media-item&src=' . rawurlencode($src), $msg);
    }

    /** Put files into a folder (folders only sort the Media page; addresses don't change). */
    private function rPostMediaMove(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [$srcs])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $folder = $this->req->input('folder');
        $n = $this->media(true)->move($srcs, $folder);
        $this->draftDone();
        $msg = $folder === '' ? $this->tr('Took {n} file out of its folder.|Took {n} files out of their folders.', ['n' => $n])
            : $this->tr('Moved {n} file to {folder}.|Moved {n} files to {folder}.', ['n' => $n, 'folder' => $folder]);
        $back = $this->req->input('back');
        return $this->doneAt($back === 'item' ? 'r=media-item&src=' . rawurlencode($srcs[0]) : 'r=media' . ($folder !== '' ? '&folder=' . rawurlencode($folder) : ''), $msg);
    }

    /** Delete files from the draft. They stay on the live site until the change is published. */
    private function rPostMediaDelete(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [$srcs])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $lib = $this->media(true);
        foreach ($srcs as $src) {
            $lib->delete($src);
        }
        $this->draftDone();
        $this->db->audit('editor', 'media-delete', implode(', ', $srcs), $this->user());
        (new Previews($this->app))->rebuild('draft:' . $this->owner());
        return $this->doneAt('r=media', $this->tr('Deleted {n} file from your draft. It disappears from the site when your changes are published.|Deleted {n} files from your draft. They disappear from the site when your changes are published.', ['n' => count($srcs)]));
    }

    /** Add, rename or remove a (virtual) folder. */
    private function rPostMediaFolder(): Response
    {
        $lib = $this->media(true);
        $folder = $this->req->input('folder');
        switch ($this->req->input('action')) {
            case 'add':
                $path = $lib->addFolder($this->req->input('name'), $this->req->input('parent'));
                $msg = $this->tr('Folder {folder} added.', ['folder' => $path]);
                break;
            case 'rename':
                $path = $lib->renameFolder($folder, $this->req->input('name'));
                $msg = $this->tr('Folder renamed to {folder}.', ['folder' => $path]);
                break;
            case 'delete':
                $moved = $lib->deleteFolder($folder);
                $path = str_contains($folder, '/') ? substr($folder, 0, (int) strrpos($folder, '/')) : '';
                $msg = $this->tr('Folder {folder} removed. Its files were kept.', ['folder' => $folder]) . ($moved ? ' ' . $this->tr('{n} file moved up a level.|{n} files moved up a level.', ['n' => $moved]) : '');
                break;
            default:
                throw new LouException($this->tr('Unknown action'));
        }
        $this->draftDone();
        return $this->doneAt('r=media' . ($path !== '' ? '&folder=' . rawurlencode($path) : ''), $msg);
    }

    /** Clean up: the uploads nothing uses, ticked, to delete them in one go. */
    private function rGetMediaCleanup(): Response
    {
        $this->draft()->rebase();
        $lib = $this->media();
        $items = array_values(array_filter($lib->filter($lib->withUsage($lib->items()), ':unused', '', '', 'old'), fn ($i) => !$i['theme']));
        return $this->page($this->tr('Clean up unused files'), 'media-cleanup', [
            'items' => $items,
            'bytes' => array_sum(array_column($items, 'size')),
        ]);
    }

    /** Delete the ticked unused uploads. Each one is checked again, so a file that got used meanwhile is kept. */
    private function rPostMediaCleanup(): Response
    {
        $srcs = $this->req->post['src'] ?? [];
        $srcs = array_values(array_filter(array_map('strval', is_array($srcs) ? $srcs : [])));
        if ($srcs === []) {
            throw new LouException($this->tr('Choose at least one file'));
        }
        $lib = $this->media(true);
        $deleted = $kept = 0;
        foreach ($srcs as $src) {
            if (!MediaLibrary::isUpload($src) || $lib->item($src) === null || $lib->usage($src) !== []) {
                $kept++;
                continue;
            }
            $lib->delete($src);
            $deleted++;
        }
        $this->draftDone();
        if ($deleted) {
            $this->db->audit('editor', 'media-cleanup', "$deleted files", $this->user());
            (new Previews($this->app))->rebuild('draft:' . $this->owner());
        }
        return $this->doneAt('r=media', $this->tr('Deleted {n} unused file from your draft.|Deleted {n} unused files from your draft.', ['n' => $deleted])
            . ($kept ? ' ' . $this->tr('{n} file was kept, because it is in use now.|{n} files were kept, because they are in use now.', ['n' => $kept]) : '')
            . ' ' . $this->tr('Until you publish, you can bring them back on the Review page; after that, under History.'));
    }

    /** Record a change made straight in the draft's files; drop the draft if nothing differs any more. */
    private function draftDone(): void
    {
        $d = $this->draft();
        $d->touch();
        if (!$d->hasChanges()) {
            $d->discard();
        }
    }

    /**
     * Store one uploaded file in $siteDir: images through ImageProcessor, everything else through FileUpload.
     * $replace: the address of a file to overwrite (same type).
     * @return array{src: string, width?: int, height?: int, size?: int}
     */
    private function storeUpload(string $tmp, string $name, string $siteDir, ?string $replace = null, ?array $crop = null): array
    {
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $image = in_array($ext, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
        if ($replace !== null) {
            $wasImage = MediaLibrary::typeOf($replace) === 'image';
            if ($wasImage !== $image || (!$image && strtolower(pathinfo($replace, PATHINFO_EXTENSION)) !== $ext)) {
                throw new LouException($this->tr('Replace it with a file of the same type, so its address stays the same'));
            }
            if (!$image && !MediaLibrary::isUpload($replace)) {
                throw new LouException($this->tr('Only uploaded files can be replaced'));
            }
        }
        if ($image) {
            return $this->images()->process($tmp, $name, $siteDir, $replace, $crop);
        }
        if (!isset(FileUpload::VIDEO[$ext]) && !isset(FileUpload::FILES[$ext])) {
            throw new LouException($this->tr('This type of file is not allowed'));
        }
        return (new FileUpload())->process($tmp, $name, $siteDir, isset(FileUpload::VIDEO[$ext]) ? 'video' : 'file', $replace);
    }

    /**
     * Uploaded files of a form field, as a list (one file or name[] with several).
     * @return list<array{tmp_name: string, name: string}>
     */
    private function uploadedFiles(string $field): array
    {
        $f = $this->req->files[$field] ?? null;
        if (!is_array($f)) {
            return [];
        }
        $list = [];
        if (is_array($f['name'] ?? null)) {
            foreach (array_keys($f['name']) as $k) {
                $list[] = ['name' => (string) $f['name'][$k], 'tmp_name' => (string) ($f['tmp_name'][$k] ?? ''), 'error' => (int) ($f['error'][$k] ?? UPLOAD_ERR_NO_FILE)];
            }
        } else {
            $list[] = ['name' => (string) ($f['name'] ?? ''), 'tmp_name' => (string) ($f['tmp_name'] ?? ''), 'error' => (int) ($f['error'] ?? UPLOAD_ERR_NO_FILE)];
        }
        $out = [];
        foreach ($list as $one) {
            if ($one['error'] === UPLOAD_ERR_NO_FILE) {
                continue;
            }
            if ($one['error'] !== UPLOAD_ERR_OK || !$this->isUploaded($one['tmp_name'])) {
                throw new LouException($this->tr('Upload failed (the file may be too large for the server)'));
            }
            $out[] = ['tmp_name' => $one['tmp_name'], 'name' => $one['name']];
        }
        return $out;
    }

    /** What the upload fields accept. */
    private function mediaAccept(): string
    {
        return implode(',', ['image/jpeg', 'image/png', 'image/webp', 'image/gif', ...array_map(fn ($e) => ".$e", array_keys(FileUpload::VIDEO + FileUpload::FILES))]);
    }

    /**
     * Where a file is used, for people: a name for each place and a link to change it when there is one.
     * @param list<string> $paths site files that mention it
     * @return list<array{label: string, href: ?string, kind: string}>
     */
    private function mediaUses(array $paths): array
    {
        $dir = $this->draft()->app()->siteDir;
        $tr = fn (string $s, array $v = []): string => $this->tr($s, $v);
        $out = [];
        foreach ($paths as $p) {
            $contents = is_file("$dir/$p") ? (string) file_get_contents("$dir/$p") : null;
            $href = null;
            if (preg_match('#^content/pages/([^/]+)/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=edit&page=' . rawurlencode($m[1]) . '&lang=' . $m[2];
            } elseif (preg_match('#^content/entries/([^/]+)/([^/]+)/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=entry&collection=' . rawurlencode($m[1]) . '&id=' . rawurlencode($m[2]) . '&lang=' . $m[3];
            } elseif (preg_match('#^content/entries/([^/]+)/([^/]+)/shared\.json$#', $p, $m)) {
                $href = '?r=entry&collection=' . rawurlencode($m[1]) . '&id=' . rawurlencode($m[2]);
            } elseif (preg_match('#^content/site/([a-z]{2})\.json$#', $p, $m)) {
                $href = '?r=site-details&lang=' . $m[1];
            } elseif ($p === CustomCss::FILE) {
                $href = '?r=custom-css';
            }
            $kind = match (true) {
                str_starts_with($p, 'templates/'), str_starts_with($p, 'assets/'), $p === CustomCss::FILE => 'theme',
                str_starts_with($p, 'content/')                                 => 'content',
                default                                                         => 'settings',
            };
            $out[] = ['label' => ChangeList::label($p, $contents, $tr), 'href' => $href, 'kind' => $kind, 'path' => $p];
        }
        return $out;
    }
}
