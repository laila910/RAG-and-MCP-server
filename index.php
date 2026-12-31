<?php // start of PHP code
// ==========================================================================
// index.php: the INDEXING pipeline. Run it once, and again when the PDFs change:
//     docker exec rag-php php index.php
// FLOW (the order the lines run):
//   1. Load lib.php and start a timer.
//   2. Connect to PostgreSQL and EMPTY the table (so running twice never duplicates).
//   3. Prepare one INSERT and start a transaction.
//   4. For each PDF in docs/ -> for each page: read -> clean -> chunk -> embed -> INSERT each chunk.
//   5. Commit (save everything at once) and print the total and the time.
// ==========================================================================
declare(strict_types=1);                        // strict types: a wrong argument type fails early
require __DIR__ . '/lib.php';                   // load db(), pdfPages(), cleanText(), chunkText(), embed(), toVector()

$start = microtime(true);                       // remember the start time, to print how long indexing took
$pdo   = db();                                  // open the database connection

// Start clean each run, so running it twice doesn't create duplicates
$pdo->exec('TRUNCATE chunks RESTART IDENTITY'); // delete every row and reset the id counter to 1

$insert = $pdo->prepare(                        // prepare the INSERT once and reuse it for every chunk (faster, and safe from SQL injection)
    'INSERT INTO chunks (source, page, text, embedding) VALUES (:source, :page, :text, :embedding)'   // :name = a placeholder filled in by execute()
);                                              // end of prepare()

$pdo->beginTransaction();                       // all rows saved together, or none if something fails
$total = 0;                                     // counts chunks across all files

foreach (glob(__DIR__ . '/docs/*.pdf') as $file) {   // every PDF file in the docs/ folder
    $source = basename($file);                  // e.g. hr-policy.pdf
    $label  = pathinfo($file, PATHINFO_FILENAME); // e.g. hr-policy
    $count  = 0;                                // chunks in this file

    foreach (pdfPages($file) as $page => $raw) {   // each page: $page = its number, $raw = its text
        $chunks = chunkText(cleanText($raw));   // clean the text, then split it into ~120-word overlapping chunks
        if (!$chunks) {                         // no chunks on this page?
            continue;                           // page with only a picture: nothing to index
        }                                       // end of the empty-page check

        // Contextual retrieval: say which document and page each chunk comes from
        $forEmbedding = array_map(fn ($c) => "Document: $label, page $page. $c", $chunks);   // put "Document: hr-policy, page 2." before each chunk (only for embedding)
        $vectors      = embed($forEmbedding);   // one Ollama call for all chunks on this page

        foreach ($chunks as $i => $chunk) {     // save each chunk with its vector ($i = same position in both lists)
            $insert->execute([                  // run the prepared INSERT with these values:
                ':source'    => $source,        // which file, for the citation
                ':page'      => $page,          // which page, for the citation
                ':text'      => $chunk,          // store the plain chunk (no label) for display
                ':embedding' => toVector($vectors[$i]),   // the 1024 numbers, written as '[0.1,0.2,...]' for pgvector
            ]);                                 // end of the values
            $count++;                           // one more chunk in this file
        }                                       // end of the chunk loop
    }                                           // end of the page loop
    echo str_pad($source, 24), "$count chunks\n";   // print e.g. "hr-policy.pdf           4 chunks" (str_pad lines up the column)
    $total += $count;                           // add this file's chunks to the total
}                                               // end of the file loop

$pdo->commit();                                 // save all rows now (nothing was saved before this line)
printf("Done: %d chunks in %.1f seconds\n", $total, microtime(true) - $start);   // e.g. "Done: 20 chunks in 9.8 seconds"
