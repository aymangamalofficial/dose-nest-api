<?php

declare(strict_types=1);

namespace DoseNest\Docs;

use DoseNest\Exceptions\ApiException;
use DoseNest\Support\Response;

/**
 * Zero-dependency Markdown-to-HTML documentation portal serving README.md and docs/*.md.
 * Uses a strict slug whitelist so arbitrary filesystem paths can never be read.
 */
final class DocsRenderer
{
    /** @var array<string, array{title: string, file: string}> */
    private const DOCS_MAP = [
        'readme' => ['title' => 'README — Overview', 'file' => 'README.md'],
        '01-PROJECT-OVERVIEW' => ['title' => '01 — Project Overview', 'file' => 'docs/01-PROJECT-OVERVIEW.md'],
        '02-DATABASE-SCHEMA' => ['title' => '02 — Database Schema', 'file' => 'docs/02-DATABASE-SCHEMA.md'],
        '03-API-REFERENCE' => ['title' => '03 — API Reference', 'file' => 'docs/03-API-REFERENCE.md'],
        '04-FLUTTER-INTEGRATION' => ['title' => '04 — Flutter Integration', 'file' => 'docs/04-FLUTTER-INTEGRATION.md'],
        '05-EMBEDDED-INTEGRATION' => ['title' => '05 — Embedded Integration', 'file' => 'docs/05-EMBEDDED-INTEGRATION.md'],
        '06-SCHEDULING-AND-COMMAND-FLOW' => ['title' => '06 — Scheduling & Command Flow', 'file' => 'docs/06-SCHEDULING-AND-COMMAND-FLOW.md'],
        '07-SECURITY' => ['title' => '07 — Security', 'file' => 'docs/07-SECURITY.md'],
        '08-SETUP-AND-DEPLOYMENT' => ['title' => '08 — Setup & Deployment', 'file' => 'docs/08-SETUP-AND-DEPLOYMENT.md'],
        '09-TESTING' => ['title' => '09 — Testing', 'file' => 'docs/09-TESTING.md'],
        '10-AI-HANDOFF' => ['title' => '10 — AI Handoff', 'file' => 'docs/10-AI-HANDOFF.md'],
    ];

    public function __construct(private readonly string $baseDir)
    {
    }

    public function render(string $slug = 'readme'): Response
    {
        $normalized = preg_replace('/\.md$/i', '', trim($slug, '/')) ?? '';
        if ($normalized === '' || strtolower($normalized) === 'readme') {
            $normalized = 'readme';
        }

        if (!isset(self::DOCS_MAP[$normalized])) {
            throw ApiException::notFound('Documentation page not found.');
        }

        $meta = self::DOCS_MAP[$normalized];
        $filePath = $this->baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $meta['file']);
        if (!is_file($filePath)) {
            throw ApiException::notFound('Documentation file missing.');
        }

        $markdown = file_get_contents($filePath);
        if ($markdown === false) {
            throw ApiException::notFound('Unable to read documentation file.');
        }

        $contentHtml = $this->markdownToHtml($markdown);
        $pageHtml = $this->wrapLayout($meta['title'], $normalized, $contentHtml);

        return Response::html($pageHtml, 200);
    }

    private function markdownToHtml(string $markdown): string
    {
        $lines = preg_split("/\r\n|\n|\r/", $markdown) ?: [];
        $html = '';
        $count = count($lines);
        $i = 0;

        while ($i < $count) {
            $line = $lines[$i];

            // Fenced code blocks (3+ backticks)
            if (preg_match('/^(`{3,})\s*([a-zA-Z0-9_-]*)\s*$/', $line, $m)) {
                $fence = $m[1];
                $lang = strtolower($m[2]);
                $codeLines = [];
                $i++;
                while ($i < $count && !preg_match('/^' . preg_quote($fence, '/') . '\s*$/', $lines[$i])) {
                    $codeLines[] = $lines[$i];
                    $i++;
                }
                $i++; // consume closing fence
                $codeText = implode("\n", $codeLines);
                if ($lang === 'mermaid') {
                    $html .= '<div class="mermaid-wrap"><pre class="mermaid">' . htmlspecialchars($codeText, ENT_QUOTES, 'UTF-8') . "</pre></div>\n";
                } else {
                    $langAttr = $lang !== '' ? ' data-lang="' . htmlspecialchars($lang, ENT_QUOTES, 'UTF-8') . '"' : '';
                    $html .= "<pre{$langAttr}><code>" . htmlspecialchars($codeText, ENT_QUOTES, 'UTF-8') . "</code></pre>\n";
                }
                continue;
            }

            // Blank line
            if (trim($line) === '') {
                $i++;
                continue;
            }

            // Horizontal rule
            if (preg_match('/^\s*(?:-{3,}|\*{3,}|_{3,})\s*$/', $line)) {
                $html .= "<hr>\n";
                $i++;
                continue;
            }

            // Headings
            if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
                $level = strlen($m[1]);
                $text = $this->renderInline($m[2]);
                $id = preg_replace('/[^a-z0-9]+/', '-', strtolower(strip_tags($m[2]))) ?? '';
                $id = trim($id, '-');
                $html .= "<h{$level} id=\"{$id}\">{$text}</h{$level}>\n";
                $i++;
                continue;
            }

            // Tables (header + separator row)
            if (
                str_contains($line, '|')
                && ($i + 1) < $count
                && preg_match('/^\s*\|?(?:\s*:?-{3,}:?\s*\|)+\s*:?-{3,}:?\s*\|?\s*$/', $lines[$i + 1])
            ) {
                $headers = $this->splitTableRow($line);
                $i += 2; // skip header + separator
                $rows = [];
                while ($i < $count && str_contains($lines[$i], '|') && trim($lines[$i]) !== '') {
                    $rows[] = $this->splitTableRow($lines[$i]);
                    $i++;
                }

                $html .= "<div class=\"table-wrap\"><table><thead><tr>";
                foreach ($headers as $cell) {
                    $html .= '<th>' . $this->renderInline($cell) . '</th>';
                }
                $html .= "</tr></thead><tbody>\n";
                foreach ($rows as $row) {
                    $html .= '<tr>';
                    foreach ($headers as $idx => $_) {
                        $cell = $row[$idx] ?? '';
                        $html .= '<td>' . $this->renderInline($cell) . '</td>';
                    }
                    $html .= "</tr>\n";
                }
                $html .= "</tbody></table></div>\n";
                continue;
            }

            // Blockquotes / GitHub Alerts
            if (preg_match('/^>\s?(.*)$/', $line)) {
                $quoteLines = [];
                while ($i < $count && preg_match('/^>\s?(.*)$/', $lines[$i], $qm)) {
                    $quoteLines[] = $qm[1];
                    $i++;
                }
                $alertClass = '';
                if ($quoteLines !== [] && preg_match('/^\[!(NOTE|TIP|IMPORTANT|WARNING|CAUTION)\]$/i', trim($quoteLines[0]), $am)) {
                    $type = strtoupper($am[1]);
                    $alertClass = ' class="alert alert-' . strtolower($type) . '"';
                    $quoteLines[0] = "**{$type}:**";
                }
                $inner = implode("<br>\n", array_map([$this, 'renderInline'], $quoteLines));
                $html .= "<blockquote{$alertClass}>{$inner}</blockquote>\n";
                continue;
            }

            // Unordered list
            if (preg_match('/^\s*[-*+]\s+(.+)$/', $line)) {
                $html .= "<ul>\n";
                while ($i < $count && preg_match('/^\s*[-*+]\s+(.+)$/', $lines[$i], $lm)) {
                    $html .= '<li>' . $this->renderInline($lm[1]) . "</li>\n";
                    $i++;
                }
                $html .= "</ul>\n";
                continue;
            }

            // Ordered list
            if (preg_match('/^\s*\d+\.\s+(.+)$/', $line)) {
                $html .= "<ol>\n";
                while ($i < $count && preg_match('/^\s*\d+\.\s+(.+)$/', $lines[$i], $lm)) {
                    $html .= '<li>' . $this->renderInline($lm[1]) . "</li>\n";
                    $i++;
                }
                $html .= "</ol>\n";
                continue;
            }

            // Paragraph
            $paraLines = [];
            while (
                $i < $count
                && trim($lines[$i]) !== ''
                && !preg_match('/^(#{1,6}\s|```|>|\s*[-*+]\s|\s*\d+\.\s|\s*[-*_]{3,}\s*$)/', $lines[$i])
            ) {
                $paraLines[] = trim($lines[$i]);
                $i++;
            }
            $html .= '<p>' . $this->renderInline(implode(' ', $paraLines)) . "</p>\n";
        }

        return $html;
    }

    /**
     * @return list<string>
     */
    private function splitTableRow(string $line): array
    {
        $trimmed = trim($line);
        $trimmed = trim($trimmed, '|');
        return array_map('trim', explode('|', $trimmed));
    }

    private function renderInline(string $text): string
    {
        // Protect inline code spans first
        $placeholders = [];
        $text = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$placeholders): string {
            $key = '%%CODE_' . count($placeholders) . '%%';
            $placeholders[$key] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</code>';
            return $key;
        }, $text) ?? $text;

        $escaped = htmlspecialchars($text, ENT_QUOTES, 'UTF-8');

        // Links [label](target)
        $escaped = preg_replace_callback('/\[([^\]]+)\]\(([^)]+)\)/', function (array $m): string {
            $label = $m[1];
            $href = html_entity_decode($m[2], ENT_QUOTES, 'UTF-8');
            $resolvedHref = $this->rewriteDocHref($href);
            $external = str_starts_with($resolvedHref, 'http://') || str_starts_with($resolvedHref, 'https://');
            $extra = $external ? ' target="_blank" rel="noopener noreferrer"' : '';
            return '<a href="' . htmlspecialchars($resolvedHref, ENT_QUOTES, 'UTF-8') . '"' . $extra . '>' . $label . '</a>';
        }, $escaped) ?? $escaped;

        // Bold & italic
        $escaped = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $escaped) ?? $escaped;
        $escaped = preg_replace('/\*([^*]+)\*/', '<em>$1</em>', $escaped) ?? $escaped;

        return strtr($escaped, $placeholders);
    }

    private function rewriteDocHref(string $href): string
    {
        if (preg_match('/^(?:file:\/\/.*\/|docs\/)?(\d{2}-[A-Z0-9-]+)\.md$/i', $href, $m)) {
            return '/docs/' . $m[1];
        }
        if (preg_match('/^(?:file:\/\/.*\/)?README\.md$/i', $href)) {
            return '/docs';
        }
        // Rewrite local file:///.../src/... links to GitHub repository links
        if (preg_match('/^file:\/\/\/.*\/Dose(?:%20|\s)Nest(?:%20|\s)API\/(.+)$/i', $href, $m)) {
            $relPath = str_replace('%20', ' ', $m[1]);
            return 'https://github.com/aymangamalofficial/dose-nest-api/blob/main/' . $relPath;
        }
        return $href;
    }

    private function wrapLayout(string $title, string $activeSlug, string $contentHtml): string
    {
        $navHtml = '';
        foreach (self::DOCS_MAP as $slug => $meta) {
            $href = $slug === 'readme' ? '/docs' : '/docs/' . $slug;
            $activeClass = $slug === $activeSlug ? ' class="active"' : '';
            $label = htmlspecialchars($meta['title'], ENT_QUOTES, 'UTF-8');
            $navHtml .= "<a href=\"{$href}\"{$activeClass}>{$label}</a>\n";
        }

        $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$safeTitle} — Dose Nest API Docs</title>
  <style>
    :root {
      --bg: #0b1120;
      --panel: #111827;
      --border: #1f2937;
      --text: #e5e7eb;
      --muted: #9ca3af;
      --accent: #38bdf8;
      --accent-soft: rgba(56, 189, 248, 0.12);
      --code-bg: #0f172a;
    }
    * { box-sizing: border-box; }
    body {
      margin: 0;
      font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
      background: var(--bg);
      color: var(--text);
      line-height: 1.65;
      display: flex;
      min-height: 100vh;
    }
    aside {
      width: 290px;
      flex-shrink: 0;
      background: var(--panel);
      border-right: 1px solid var(--border);
      padding: 20px 14px;
      position: sticky;
      top: 0;
      height: 100vh;
      overflow-y: auto;
    }
    .brand {
      font-weight: 700;
      font-size: 1.05rem;
      color: #fff;
      padding: 0 10px 14px;
      border-bottom: 1px solid var(--border);
      margin-bottom: 12px;
    }
    .brand small { display: block; color: var(--accent); font-weight: 500; font-size: 0.78rem; margin-top: 2px; }
    nav a {
      display: block;
      padding: 8px 10px;
      border-radius: 8px;
      color: var(--muted);
      text-decoration: none;
      font-size: 0.9rem;
      margin-bottom: 3px;
    }
    nav a:hover { background: rgba(255,255,255,0.04); color: #fff; }
    nav a.active { background: var(--accent-soft); color: var(--accent); font-weight: 600; }
    .meta-links {
      margin-top: 16px;
      padding-top: 14px;
      border-top: 1px solid var(--border);
      font-size: 0.84rem;
    }
    .meta-links a { color: var(--accent); }
    main {
      flex: 1;
      max-width: 960px;
      padding: 32px 40px 64px;
      overflow-x: hidden;
    }
    h1, h2, h3, h4 { color: #f8fafc; line-height: 1.3; margin-top: 1.6em; }
    h1 { margin-top: 0; font-size: 1.9rem; border-bottom: 1px solid var(--border); padding-bottom: 10px; }
    h2 { font-size: 1.35rem; border-bottom: 1px solid var(--border); padding-bottom: 6px; }
    a { color: var(--accent); }
    code {
      background: var(--code-bg);
      border: 1px solid var(--border);
      padding: 2px 6px;
      border-radius: 5px;
      font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
      font-size: 0.88em;
      color: #bae6fd;
    }
    pre {
      background: var(--code-bg);
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 14px 16px;
      overflow-x: auto;
    }
    pre code { border: none; padding: 0; background: transparent; color: #e2e8f0; font-size: 0.86rem; }
    .mermaid-wrap {
      background: #0f172a;
      border: 1px solid var(--border);
      border-radius: 10px;
      padding: 16px;
      overflow-x: auto;
      margin: 16px 0;
    }
    .table-wrap { overflow-x: auto; margin: 16px 0; }
    table { width: 100%; border-collapse: collapse; font-size: 0.9rem; }
    th, td { border: 1px solid var(--border); padding: 8px 12px; text-align: left; vertical-align: top; }
    th { background: var(--panel); color: #fff; }
    blockquote {
      margin: 16px 0;
      padding: 12px 16px;
      border-left: 4px solid var(--accent);
      background: var(--accent-soft);
      border-radius: 0 8px 8px 0;
    }
    blockquote.alert-warning { border-left-color: #f59e0b; background: rgba(245, 158, 11, 0.12); }
    blockquote.alert-important { border-left-color: #a855f7; background: rgba(168, 85, 247, 0.12); }
    hr { border: 0; border-top: 1px solid var(--border); margin: 24px 0; }
    @media (max-width: 860px) {
      body { flex-direction: column; }
      aside { width: 100%; height: auto; position: static; }
      main { padding: 20px; }
    }
  </style>
</head>
<body>
  <aside>
    <div class="brand">
      Dose Nest API
      <small>Medicine Box Management System</small>
    </div>
    <nav>
      {$navHtml}
    </nav>
    <div class="meta-links">
      <a href="/api/health" target="_blank" rel="noopener">API Health JSON</a><br>
      <a href="https://github.com/aymangamalofficial/dose-nest-api" target="_blank" rel="noopener">GitHub Repository</a>
    </div>
  </aside>
  <main>
    {$contentHtml}
  </main>
  <script type="module">
    import mermaid from 'https://cdn.jsdelivr.net/npm/mermaid@11/dist/mermaid.esm.min.mjs';
    mermaid.initialize({ startOnLoad: true, theme: 'dark' });
  </script>
</body>
</html>
HTML;
    }
}
