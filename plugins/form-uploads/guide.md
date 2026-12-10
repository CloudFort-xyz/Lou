## Form uploads

Forms can take files with a field whose rules start with `file`. The template needs `enctype="multipart/form-data"`
on the form and a normal file input with the same name (add `multiple` and `name="photos[]"` for more than one file).

```php
'fields' => [
  'cv'     => 'file|required|types:pdf,docx|max_kb:5000',   // one file, at most 5 MB
  'photos' => 'file|types:images|count:3|max_kb:8000',      // up to three images
],
'keep_files_days' => 90,   // optional; the admin's setting otherwise (0 = until deleted)
```

- `types:` takes extensions (jpg, png, webp, gif, pdf, docx, xlsx, pptx, odt, ods, odp, txt) or the groups
  `images`, `documents`, `text`. Without it: images and PDF. SVG, HTML, archives, old Office formats (doc, xls,
  ppt), RTF and macro-enabled files are never accepted.
- `max_kb:` is at most 20480 (20 MB); `count:` at most 10. The server's PHP limits may be lower.
- Put an `accept` attribute on the input that matches the types (for example `accept=".pdf,.docx"`).
- Files never go in emails or webhooks: the submission keeps "name (size)" and staff download them in the admin.
- A form with file fields needs a security check (built in by default) and JavaScript.
