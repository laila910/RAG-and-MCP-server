<?php // start of PHP code
// ==========================================================================
// search.php: the same hybrid search as ask.php, as a FUNCTION that RETURNS
// results instead of printing them. rag-server.php uses it.
// FLOW of ragSearch($question, $k):
//   1. Meaning: embed the question, get the 50 closest chunks, give each an RRF score from its rank.
//   2. Keywords: find chunks containing the question's words, add their share of the RRF score.
//   3. Sort by the combined score, keep k, return only source, page, score and text.
// ==========================================================================
declare(strict_types=1);                                    // strict types: a wrong argument type fails early
require_once __DIR__ . '/lib.php';                          // load db(), embed(), toVector(); require_once = never load it twice

// Words worth searching for: 3+ letters, minus common question words
function ragKeywords(string $q): array                      // named ragKeywords (not keywords) so it never clashes with ask.php
{                                                           // start of ragKeywords()
    $stop = ['the','and','for','with','what','which','when','where','who','how','many','much','can',   // stop words: they appear in every question
             'does','did','are','was','were','you','your','get','have','has','from','that','this',     // and say nothing about the topic,
             'used','use','any','our','about','into','there','its','why'];                             // so we never search for them
    preg_match_all('/[\p{L}\p{N}]+/u', mb_strtolower($q), $m);   // lower-case, then every run of letters/digits in any language (Arabic too)
    return array_values(array_unique(array_filter(          // remove duplicates and number the list from 0
        $m[0], fn ($w) => mb_strlen($w) >= 3 && !in_array($w, $stop, true)   // keep words of 3+ letters that are not stop words
    )));                                                    // end of filter, unique and values
}                                                           // end of ragKeywords()

// Hybrid search (meaning + keywords, merged with RRF). Returns results, prints nothing:
// in an STDIO server, any stray output would break the protocol.
function ragSearch(string $question, int $k = 5): array     // takes a question and how many results, returns the best passages
{                                                           // start of ragSearch()
    $pdo = db();                                            // database connection

    // 1) Meaning: closest chunks by cosine distance
    $q = toVector(embed([$question])[0]);                   // the question as 1024 numbers, same model as the documents
    // The SQL below means: return id, file, page, text and score = 1 - cosine distance;
    // closest first, top 50. :q1 and :q2 are the same vector (PDO can't reuse one placeholder).
    $s = $pdo->prepare(                                     // prepare the meaning-search query
        'SELECT id, source, page, text, 1 - (embedding <=> CAST(:q1 AS vector)) AS score
           FROM chunks ORDER BY embedding <=> CAST(:q2 AS vector) LIMIT 50'
    );                                                      // end of prepare()
    $s->execute([':q1' => $q, ':q2' => $q]);                // run it with the question vector
    $rows = [];                                             // results keyed by chunk id
    foreach ($s->fetchAll() as $i => $r) {                  // each meaning result, $i + 1 = its rank
        $rows[$r['id']] = $r + ['rrf' => 1 / (60 + $i + 1)];   // keep the row plus the meaning part of the RRF score
    }                                                       // end of the meaning loop

    // 2) Keywords: chunks containing the exact words (OR, with prefix matching)
    $terms = ragKeywords($question);                        // the useful words of the question
    if ($terms) {                                           // a question like "how can I?" may have none
        $tsq = implode(' | ', array_map(fn ($t) => $t . ':*', $terms));   // e.g. "leave:* | annual:*" (| = OR, :* = prefix)
        // The SQL below means: return the ids of chunks whose words match (@@),
        // best match first (ts_rank), top 50.
        $kq  = $pdo->prepare(                               // prepare the keyword-search query
            "SELECT id FROM chunks WHERE tsv @@ to_tsquery('simple', :t1)
              ORDER BY ts_rank(tsv, to_tsquery('simple', :t2)) DESC LIMIT 50"
        );                                                  // end of prepare()
        $kq->execute([':t1' => $tsq, ':t2' => $tsq]);       // run it (same query text for both placeholders)
        foreach ($kq->fetchAll() as $i => $r) {             // each keyword result, $i + 1 = its rank
            if (isset($rows[$r['id']])) {                   // only chunks the meaning search already loaded
                $rows[$r['id']]['rrf'] += 1 / (60 + $i + 1);   // RRF: ranked well by both = goes up
            }                                               // end of the check
        }                                                   // end of the keyword loop
    }                                                       // end of "if ($terms)"

    // 3) Best combined rank first, keep k, return only what the model needs
    usort($rows, fn ($a, $b) => $b['rrf'] <=> $a['rrf']);   // highest combined score first
    return array_map(fn ($h) => [                           // reshape each row, keeping only what Claude needs:
        'source' => $h['source'],                           // the file name, for the citation
        'page'   => (int) $h['page'],                       // the page number, for the citation
        'score'  => round((float) $h['score'], 2),          // the meaning score, 2 decimals (used for low_match)
        'text'   => $h['text'],                             // the passage Claude reads and answers from
    ], array_slice($rows, 0, $k));                          // only the top k rows
}                                                           // end of ragSearch()
