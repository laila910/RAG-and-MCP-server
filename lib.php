<?php // start of PHP code
// ==========================================================================
// lib.php: shared helper functions. Nothing runs here by itself:
// index.php, ask.php and search.php load this file and call these functions.
//   index.php  -> pdfPages() -> cleanText() -> chunkText() -> embed() -> toVector() -> db()
//   ask.php / search.php -> embed() -> toVector() -> db()
// ==========================================================================
declare(strict_types=1);                                            // PHP checks argument types strictly, so a wrong type fails early

// ---------- 1) Database ----------
// One connection for the whole script. Settings come from docker-compose.yml.
function db(): PDO                                                  // returns a PDO object: PHP's connection to PostgreSQL
{                                                                   // start of db()
    return new PDO(getenv('DB_DSN'), getenv('DB_USER'), getenv('DB_PASS'), [   // address, user and password come from the environment, not the code
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION, // stop with a clear error on any SQL problem
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,       // rows come back as ['column' => value]
    ]);                                                             // end of the options list and of new PDO(...)
}                                                                   // end of db()

// ---------- 2) Read a PDF page by page ----------
// Returns [pageNumber => text]. Page by page, so each chunk knows where it came from.
function pdfPages(string $file): array                              // takes a PDF path, returns its pages' text
{                                                                   // start of pdfPages()
    $info = shell_exec('pdfinfo ' . escapeshellarg($file)) ?? '';   // escapeshellarg: safe even with spaces in the name
    if (!preg_match('/^Pages:\s+(\d+)/m', $info, $m)) {             // look for the line "Pages:  4" and capture the number into $m[1]
        throw new RuntimeException("Cannot read page count of $file");   // not a readable PDF: stop with a clear message
    }                                                               // end of the check
    $pages = [];                                                    // will become [1 => 'page 1 text', 2 => 'page 2 text', ...]
    for ($p = 1; $p <= (int) $m[1]; $p++) {                         // loop from page 1 to the last page
        // -f / -l = first and last page; -enc UTF-8 keeps Arabic text correct; "-" = print to output
        $cmd = sprintf('pdftotext -f %d -l %d -enc UTF-8 %s -', $p, $p, escapeshellarg($file));   // build the command for this ONE page
        $pages[$p] = (string) shell_exec($cmd);                     // run it and keep the page's text
    }                                                               // end of the page loop
    return $pages;                                                  // e.g. hr-policy.pdf gives 4 entries
}                                                                   // end of pdfPages()

// ---------- 3) Clean the text ----------
function cleanText(string $text): string                            // takes raw page text, returns clean text on one line
{                                                                   // start of cleanText()
    $text = preg_replace('/\p{Cf}/u', '', $text);   // remove invisible formatting characters from the PDF
    $lines = preg_split('/\R/u', str_replace("\f", '', $text));    // split into lines, drop page-break characters
    foreach ($lines as $i => $line) {                               // look at every line ($i = its position)
        $words = preg_split('/\s+/u', trim($line), -1, PREG_SPLIT_NO_EMPTY);   // the pieces of the line, split on spaces
        if (count($words) >= 4) {                                   // only lines with 4+ pieces can be "split letters"
            $short = count(array_filter($words, fn ($w) => mb_strlen($w) <= 2));   // how many pieces are only 1-2 letters long
            // "P e rform a n ce" -> most pieces are 1-2 letters, so join them: "Performance"
            if ($short / count($words) >= 0.5) {                    // half or more are tiny pieces: the slide design split the letters
                $lines[$i] = implode('', $words);                   // glue the pieces back together, without spaces
            }                                                       // end of "is it split letters?"
        }                                                           // end of "4+ pieces?"
    }                                                               // end of the line loop
    $text = implode(' ', $lines);                                   // join the lines back into one text
    return trim(preg_replace('/\s+/u', ' ', $text));               // many spaces/newlines -> one space
}                                                                   // end of cleanText()

// ---------- 4) Split into overlapping chunks ----------
// $size words per chunk, the last $overlap words repeated at the start of the next chunk.
function chunkText(string $text, int $size = 120, int $overlap = 30): array   // defaults: 120 words per chunk, 30 shared with the next
{                                                                   // start of chunkText()
    $words = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);  // the text as a list of words
    if (!$words) {                                                  // no words at all?
        return [];                                                  // empty page (only a picture) -> no chunks
    }                                                               // end of the empty check
    $chunks = [];                                                   // the chunks we build
    for ($start = 0; $start < count($words); $start += $size - $overlap) {   // step forward 90 words (120 - 30), so chunks overlap by 30
        $chunks[] = implode(' ', array_slice($words, $start, $size));        // take up to 120 words starting at $start
        if ($start + $size >= count($words)) {                      // did this chunk reach the last word?
            break;                                                  // this chunk already reached the end
        }                                                           // end of the end check
    }                                                               // end of the chunk loop
    return $chunks;                                                 // short page -> 1 chunk; long page -> several overlapping chunks
}                                                                   // end of chunkText()

// ---------- 5) Embeddings from Ollama ----------
// Sends one or more texts, gets one vector (1024 numbers) back for each.
function embed(array $texts): array                                 // takes a list of texts, returns a list of vectors (same order)
{                                                                   // start of embed()
    $ch = curl_init(rtrim(getenv('OLLAMA_URL'), '/') . '/api/embed');   // prepare a request to http://ollama:11434/api/embed
    curl_setopt_array($ch, [                                        // set all request options at once
        CURLOPT_POST           => true,                             // send it as a POST request
        CURLOPT_RETURNTRANSFER => true,                             // give the response back as a string instead of printing it
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],   // tell Ollama the body is JSON
        CURLOPT_POSTFIELDS     => json_encode(['model' => getenv('EMBED_MODEL'), 'input' => array_values($texts)]),   // body: {"model":"bge-m3","input":["text 1","text 2"]}
        CURLOPT_TIMEOUT        => 300,                              // the first call loads the model, so allow time
    ]);                                                             // end of the options
    $raw  = curl_exec($ch);                                         // send the request and wait for the answer
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);                  // the HTTP status code: 200 means OK
    curl_close($ch);                                                // free the connection

    $data = json_decode((string) $raw, true);                       // JSON text -> PHP array
    if ($code !== 200 || !isset($data['embeddings'])) {             // anything other than a good answer?
        throw new RuntimeException("Ollama error (HTTP $code): " . substr((string) $raw, 0, 200));   // stop and show the first 200 characters of the error
    }                                                               // end of the error check
    return $data['embeddings'];                                     // [[0.12, -0.83, ...], ...]: 1024 numbers per text
}                                                                   // end of embed()

// ---------- 6) PHP array -> pgvector text ----------
function toVector(array $v): string                                 // takes 1024 numbers, returns them as text for PostgreSQL
{                                                                   // start of toVector()
    return '[' . implode(',', $v) . ']';                            // pgvector reads '[0.12,-0.03,...]'
}                                                                   // end of toVector()
