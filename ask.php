<?php // start of PHP code
// ==========================================================================
// ask.php: the QUERY pipeline in the terminal (search only, no answer writing).
//     docker exec rag-php php ask.php "your question" [k] [--semantic]
// FLOW (the order the lines run):
//   1. Read the question, k and the --semantic switch from the command line.
//   2. Meaning search: embed the question, get the 50 closest chunks from pgvector.
//   3. Keyword search (skipped with --semantic): chunks containing the question's words.
//   4. Merge both lists with Reciprocal Rank Fusion (RRF), keep the top k.
//   5. Print each result with a preview where the most keywords appear.
//   6. If the best meaning score is below 0.45, say the documents may not contain the answer.
// ==========================================================================
declare(strict_types=1);                                    // strict types: a wrong argument type fails early
require __DIR__ . '/lib.php';                               // load db(), embed(), toVector()

// Usage: php ask.php "question" [k] [--semantic]
$args         = array_slice($argv, 1);                      // everything typed after "ask.php"
$semanticOnly = in_array('--semantic', $args, true);       // demo switch: meaning only, like before
$rest         = array_values(array_filter($args, fn ($a) => !str_starts_with($a, '--')));   // the arguments that are not switches
$question     = $rest[0] ?? '';                             // the first one is the question
$k            = (int) ($rest[1] ?? 5);                      // the second one is how many results (default 5)
if ($question === '') {                                     // no question typed?
    exit("Usage: php ask.php \"question\" [k] [--semantic]\n");   // show how to use the script and stop
}                                                           // end of the check

// Words worth searching for: 3+ letters, minus common question words
function keywords(string $q): array                         // takes the question, returns its useful words
{                                                           // start of keywords()
    $stop = ['the','and','for','with','what','which','when','where','who','how','many','much','can',   // stop words: they appear in every question
             'does','did','are','was','were','you','your','get','have','has','from','that','this',     // and say nothing about the topic,
             'used','use','any','our','about','into','there','its','why'];                             // so we never search for them
    preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($q), $m);   // letters/digits in any language
    return array_values(array_unique(array_filter(          // remove duplicates and number the list from 0
        $m[0], fn ($w) => mb_strlen($w) >= 3 && !in_array($w, $stop, true)   // keep words of 3+ letters that are not stop words
    )));                                                    // end of filter, unique and values
}                                                           // end of keywords()

$start = microtime(true);                                   // timer, to print how long the search took
$pdo   = db();                                              // database connection

// ---- 1) Meaning search: the closest chunks by cosine distance ----
$q = toVector(embed([$question])[0]);                       // the question as 1024 numbers, with the SAME model as the documents
// The SQL below (inside the quotes, so it can't carry PHP comments) means:
//   line 1: return id, file, page, text, and score = 1 - cosine distance (<=>); higher score = closer meaning
//   line 2: from the chunks table, closest first, only the top 50
//   :q1 and :q2 are the same vector: PDO can't use one named placeholder twice
$s = $pdo->prepare(                                         // prepare the meaning-search query
    'SELECT id, source, page, text, 1 - (embedding <=> CAST(:q1 AS vector)) AS score
       FROM chunks ORDER BY embedding <=> CAST(:q2 AS vector) LIMIT 50'
);                                                          // end of prepare()
$s->execute([':q1' => $q, ':q2' => $q]);                    // run it with the question vector
$semantic = $s->fetchAll();                                 // up to 50 rows, closest first

// ---- 2) Keyword search: chunks that contain the exact words ----
$terms   = keywords($question);                             // e.g. ['project', 'vector', 'database']
$keyword = [];                                              // keyword results (stay empty with --semantic)
$df      = [];                                              // how many chunks contain each word
if (!$semanticOnly && $terms) {                             // only in hybrid mode, and only if there are useful words
    $tsq = implode(' | ', array_map(fn ($t) => $t . ':*', $terms));   // OR, with prefix: project:* also finds "projects"
    // The SQL below means:
    //   line 1: return id, and rank = how well the chunk's words match the query
    //   line 2: only chunks whose words match (@@ means "matches")
    //   line 3: best match first, only the top 50
    $kq  = $pdo->prepare(                                   // prepare the keyword-search query
        "SELECT id, ts_rank(tsv, to_tsquery('simple', :t1)) AS rank
           FROM chunks WHERE tsv @@ to_tsquery('simple', :t2)
          ORDER BY rank DESC LIMIT 50"
    );                                                      // end of prepare()
    $kq->execute([':t1' => $tsq, ':t2' => $tsq]);           // run it (same query text for both placeholders)
    $keyword = $kq->fetchAll();                             // matching chunk ids, best first

    $c = $pdo->prepare("SELECT count(*) FROM chunks WHERE tsv @@ to_tsquery('simple', :t)");   // counts the chunks that contain ONE word
    foreach ($terms as $t) {                                // for each keyword...
        $c->execute([':t' => $t . ':*']);                   // ...run the count with prefix matching
        $df[$t] = (int) $c->fetchColumn();                  // e.g. ['vector' => 1, 'project' => 1, 'database' => 0]
    }                                                       // end of the count loop
    asort($df);                                             // rarest word first: it's the most telling one
}                                                           // end of the keyword search

// ---- 3) Merge with Reciprocal Rank Fusion: score = sum of 1 / (60 + rank) ----
$rows = [];                                                 // merged results, keyed by chunk id
foreach ($semantic as $i => $r) {                           // every meaning result, $i + 1 = its rank
    $rows[$r['id']] = $r + ['sem_rank' => $i + 1, 'kw_rank' => null, 'rrf' => 1 / (60 + $i + 1)];   // keep the row, its meaning rank, and the meaning part of RRF
}                                                           // end of the meaning loop
foreach ($keyword as $i => $r) {                            // every keyword result, $i + 1 = its rank
    if (isset($rows[$r['id']])) {                           // the meaning search already loaded this chunk
        $rows[$r['id']]['kw_rank'] = $i + 1;                // remember its keyword rank, for display
        $rows[$r['id']]['rrf']    += 1 / (60 + $i + 1);     // add the keyword part: high in BOTH lists = highest total
    }                                                       // end of the check
}                                                           // end of the keyword loop
$rows = array_values($rows);                                // turn the id-keyed array into a plain list
if (!$semanticOnly) {                                       // in hybrid mode...
    usort($rows, fn ($a, $b) => $b['rrf'] <=> $a['rrf']);   // best combined rank first
}                                                           // (in --semantic mode, the meaning order is kept)
$hits = array_slice($rows, 0, $k);                          // keep only the top k

// Preview: start where the MOST keywords appear close together,
// so the audience sees why this chunk matched
function snippet(string $text, array $df): string           // takes a chunk and the keyword counts, returns ~220 characters to show
{                                                           // start of snippet()
    $terms     = array_keys(array_filter($df));          // keywords found in at least one chunk
    $bestPos   = null;                                      // the best starting position found so far
    $bestCount = 0;                                         // how many keywords that position shows
    foreach ($terms as $t) {                                // try every keyword...
        $offset = 0;                                        // ...searching from the start of the chunk
        while (($pos = mb_stripos($text, $t, $offset)) !== false) {   // ...at every place it appears (ignoring case)
            $window = mb_substr($text, max(0, $pos - 60), 220);   // what the preview would show
            $count  = 0;                                    // keywords visible in this window
            foreach ($terms as $u) {                        // check every keyword
                if (mb_stripos($window, $u) !== false) {    // is it inside the window?
                    $count++;                             // how many different keywords are in view
                }                                           // end of the check
            }                                               // end of the keyword check loop
            if ($count > $bestCount) {                      // better than the best so far?
                $bestCount = $count;                        // remember how many it shows
                $bestPos   = $pos;                          // and where it starts
            }                                               // end of "better?"
            $offset = $pos + 1;                           // look for the next place this word appears
        }                                                   // end of the "every place" loop
    }                                                       // end of the "every keyword" loop
    if ($bestPos === null) {                                // no keyword found in this chunk?
        return mb_substr($text, 0, 220) . '…';            // no keyword in this chunk: show its start
    }                                                       // end of the check
    $from = max(0, $bestPos - 60);                          // start 60 characters before the match, for context
    return ($from > 0 ? '…' : '') . mb_substr($text, $from, 220) . '…';   // "…" at the start shows the preview begins mid-text
}                                                           // end of snippet()

// ---- 4) Print ----
echo "\nQuestion: $question\n";                             // repeat the question
echo 'Mode: ', $semanticOnly ? 'meaning only' : 'hybrid (meaning + keywords, RRF)';   // which search ran
echo $terms && !$semanticOnly ? '   keywords: ' . implode(', ', $terms) : '', "\n", str_repeat('-', 70), "\n";   // the keywords used, then a divider line
foreach ($hits as $i => $h) {                               // each result, $i + 1 = its position
    printf("#%d  %s, page %d   meaning %.2f (#%d)%s\n",     // the result line: rank, file, page, meaning score, meaning rank, keyword part
        $i + 1, $h['source'], $h['page'], $h['score'], $h['sem_rank'],   // the values for the first five placeholders
        $semanticOnly ? '' : ($h['kw_rank'] ? "  ·  keyword #{$h['kw_rank']}" : '  ·  keyword -'));   // keyword rank, "-" if no keyword match, nothing in --semantic mode
    echo '    ', snippet($h['text'], $df), "\n\n";          // the preview, indented
}                                                           // end of the result loop
printf("Searched %d chunks in %.2f seconds\n", count($semantic), microtime(true) - $start);   // how many chunks and how long

// Low best meaning score = the documents probably don't answer this
if (!$semantic || $semantic[0]['score'] < 0.45) {           // 0.45 comes from our tests: real questions 0.49+, "parking" 0.38
    echo "Low match: the documents may not contain the answer.\n";   // in full RAG, this is where the model says "I don't know"
}                                                           // end of the check
