<?php // start of PHP code
// ==========================================================================
// rag-server.php: an MCP server with ONE tool, rag_search, so Claude Desktop can
// search our PDFs. Claude Desktop starts it with: docker exec -i rag-php php rag-server.php
// FLOW:
//   1. Send PHP warnings to STDERR; load Composer's autoloader and search.php.
//   2. Build the server: name and version, a long session, and the rag_search tool.
//   3. run(new StdioTransport()) waits for JSON messages: initialize -> tools/list -> tools/call.
//   4. On each tools/call of rag_search, the function below runs:
//      check the query -> ragSearch() -> return results + low_match.
//      Claude Desktop then writes the answer and cites the file and page.
// ==========================================================================
declare(strict_types=1);                                    // strict types: a wrong argument type fails early

// STDOUT carries the MCP messages, so any PHP warning must go to STDERR (lesson: no echo in STDIO)
ini_set('display_errors', 'stderr');                        // a warning printed to STDOUT would corrupt the JSON and break the connection

require __DIR__ . '/vendor/autoload.php';                   // Composer's autoloader: loads the MCP SDK classes when we use them
require __DIR__ . '/search.php';                            // our ragSearch() function (it also loads lib.php)

use Mcp\Server\Server;                                      // the server builder
use Mcp\Server\Transport\StdioTransport;                    // talk over STDIN/STDOUT, what Claude Desktop uses for local servers
use Mcp\Server\Session\InMemorySessionStore;                // keeps the session in memory, for as long as we say
use Mcp\Schema\ToolAnnotations;                             // describes how a tool behaves (read-only, destructive, ...)
use Mcp\Server\Exception\ToolCallException;                 // throw this to send a clean error message back to Claude

// Read-only: the tool only searches, it never changes data
$readOnly = new ToolAnnotations(readOnlyHint: true, destructiveHint: false, idempotentHint: true);   // idempotent = calling it twice gives the same result

exit(Server::builder()                                      // build the server step by step, then run it; exit() returns its status code
    ->setServerInfo('RAG Search', '1.0.0')                  // the name and version Claude Desktop shows
    // Don't end the session after 1 hour idle (same fix as our other servers)
    ->setSession(new InMemorySessionStore(ttl: 31536000))   // ttl in seconds = 1 year, so a long-open Claude Desktop keeps working
    ->addTool(                                              // register one tool
        // The SDK reads these PHP types: $query = required string, $limit = optional integer
        static function (string $query, int $limit = 5): array {   // runs on every tools/call; the array it returns goes back to Claude
            $query = trim($query);                          // remove spaces at both ends
            if (mb_strlen($query) < 2) {                    // empty or 1-character query?
                throw new ToolCallException('query must be at least 2 characters.');   // reject it with a clear message
            }                                               // end of the check
            $limit = max(1, min($limit, 10));               // never return more than 10 passages

            $hits = ragSearch($query, $limit);              // the hybrid search from search.php
//             [
//     [
//         'source' => 'hr-policy.pdf',
//         'page'   => 2,
//         'score'  => 0.64,
//         'text'   => '2. Leave Every employee receives 21 working days of paid annual leave per year. Up to 5 unused days of annual leave can be carried over to the next year. … Sick leave is 10 paid days per year. A medical certificate is required after 2 consecutive days of absence. …',
//     ],
//     [
//         'source' => 'hr-policy.pdf',
//         'page'   => 1,
//         'score'  => 0.47,
//         'text'   => '1. Working hours and remote work Nile Tech is a fictional company used for this demo. Core working hours are 10:00 to 16:00, Sunday to Thursday. …',
//     ],
//     [
//         'source' => 'performance-2025.pdf',
//         'page'   => 3,
//         'score'  => 0.41,
//         'text'   => '…',
//     ],
// ]
            $best = $hits ? max(array_column($hits, 'score')) : 0;   // the best meaning score among the results (0 if none)

            return [                                        // what Claude receives:
                'query'     => $query,                      // the query, echoed back (handy in logs)
                'results'   => $hits,                        // source, page, score, text
                'low_match' => $best < 0.45,                 // true = the documents probably don't answer this
            ];                                              // end of the returned array
        },                                                  // end of the tool function
        'rag_search',                                       // the tool's name, as Claude sees it
        description: 'Search our internal PDFs (Nile Tech HR policy, the 2025 performance management cycle, '   // the description: Claude reads it
                   . "and Laila's résumé) by meaning and keywords, in Arabic or English. Returns the best "     // to decide WHEN to call the tool
                   . 'passages with file name, page and score. Answer only from these passages and cite the '   // and HOW to answer:
                   . 'file and page. If low_match is true, say the documents do not cover the question.',     // only from passages, with sources
        annotations: $readOnly,                             // tell Claude Desktop the tool is safe: it only reads
    )                                                       // end of addTool()
    ->build()                                               // finish building the server
    ->run(new StdioTransport()));                           // listen on STDIN/STDOUT until Claude Desktop closes the connection
    // {
    //     "query": "كام يوم إجازة مرضية؟",
    //     "results": [
    //       { "source": "hr-policy.pdf", "page": 2, "score": 0.64, "text": "2. Leave Every employee receives 21 …" },
    //       { "source": "hr-policy.pdf", "page": 1, "score": 0.47, "text": "1. Working hours and remote work …" },
    //       { "source": "performance-2025.pdf", "page": 3, "score": 0.41, "text": "…" }
    //     ],
    //     "low_match": false
    //   }