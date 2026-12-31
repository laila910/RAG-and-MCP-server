# RAG and MCP Server

Search your own PDF files by meaning and keywords, and let Claude Desktop answer questions from them with the file name and page number as the source.

The project is written in plain PHP and has two parts:

- **RAG (Retrieval-Augmented Generation):** reads PDFs, splits them into chunks, turns each chunk into a vector, and finds the best passages for a question.
- **MCP server (Model Context Protocol):** exposes that search as a tool named `rag_search`, so Claude Desktop can call it.

Embeddings and search run locally in Docker. When you use the tool from Claude Desktop, the passages it finds are sent to Claude so it can write the answer.

## How it works

```text
INDEXING (index.php)
PDFs in docs/ -> read each page -> clean text -> split into chunks -> embed (bge-m3) -> PostgreSQL + pgvector

SEARCHING (ask.php or rag-server.php)
question -> embed ----> meaning search (top 50) --+
         -> keywords -> keyword search (top 50) --+-> merge with RRF -> best passages with file and page

ANSWERING
Claude Desktop -> rag_search tool -> passages -> Claude writes the answer and cites the source
```

- **Chunks:** 120 words each, with 30 words shared with the next chunk.
- **Hybrid search:** meaning and keyword results are merged with Reciprocal Rank Fusion (RRF).
- **Languages:** the embedding model is multilingual, so questions can be in Arabic or English.
- **Low match:** if the best meaning score is below 0.45, the result is flagged so Claude can say the documents do not cover the question.

## Containers

| Container | Purpose |
|---|---|
| `rag-db` | PostgreSQL 17 with pgvector: stores the chunks and vectors |
| `rag-ollama` | Ollama running `bge-m3`: turns text into 1024 numbers |
| `rag-php` | PHP 8.3: runs the indexing, search and MCP server scripts |

## Project files

| File | Purpose |
|---|---|
| `docs/` | The PDFs to search. Includes a sample HR policy for a fictional company |
| `index.php` | Indexes every PDF in `docs/` |
| `ask.php` | Searches from the terminal |
| `search.php` | The hybrid search function used by the MCP server |
| `rag-server.php` | The MCP server with the `rag_search` tool |
| `lib.php` | Shared helpers: database, PDF reading, cleaning, chunking, embeddings |
| `init.sql` | Creates the `chunks` table and its indexes |
| `docker-compose.yml`, `Dockerfile` | The container setup |

## Setup

You need Git, Docker with Docker Compose, and Claude Desktop (only for the MCP part). The `bge-m3` model is a download of about 1.2 GB.

**1. Clone the repository**

```bash
git clone https://github.com/laila910/RAG-and-MCP-server.git
cd RAG-and-MCP-server
```

**2. Start the containers**

```bash
docker compose up -d --build
```

**3. Install the PHP dependencies**

```bash
docker exec rag-php composer install
```

**4. Download the embedding model** (only needed once)

```bash
docker exec rag-ollama ollama pull bge-m3
```

**5. Add your PDFs**

Copy them into `docs/`. The PDFs must contain real text; scanned images are not supported. New files in `docs/` are ignored by Git, so private documents are not committed by accident.

**6. Index the PDFs**

```bash
docker exec rag-php php index.php
```

Run this again whenever the PDFs change. It empties the table and rebuilds it.

## Search from the terminal

```bash
# Hybrid search, 5 results
docker exec rag-php php ask.php "How many days of annual leave do I get?"

# Only 3 results
docker exec rag-php php ask.php "What is the meal limit on business trips?" 3

# Meaning search only, without keywords
docker exec rag-php php ask.php "Can I work from home?" --semantic
```

This shows the matching passages. It does not write an answer; that is Claude's job in the next step.

## Connect to Claude Desktop

1. In Claude Desktop, open **Settings > Developer > Edit Config**.
2. Add the server to `claude_desktop_config.json`:

   ```json
   {
     "mcpServers": {
       "rag-search": {
         "command": "docker",
         "args": ["exec", "-i", "rag-php", "php", "rag-server.php"]
       }
     }
   }
   ```

   If Docker is only installed inside WSL on Windows, use this entry instead:

   ```json
   "rag-search": {
     "command": "wsl",
     "args": ["docker", "exec", "-i", "rag-php", "php", "rag-server.php"]
   }
   ```

3. Quit Claude Desktop completely and open it again. The containers must be running.
4. Ask a question such as *"How many sick days do I have per year?"*

If you use your own PDFs, also update the tool description in `rag-server.php`. Claude reads it to decide when to use the tool.

### The `rag_search` tool

| | Name | Description |
|---|---|---|
| Input | `query` | The question, at least 2 characters |
| Input | `limit` | Number of passages, 1 to 10 (default 5) |
| Output | `results` | Passages with `source`, `page`, `score` and `text` |
| Output | `low_match` | `true` when the documents probably do not contain the answer |

## Stop or reset

```bash
docker compose down       # stop, keep the data
docker compose down -v    # stop and delete the database and the downloaded model
```

## Troubleshooting

| Problem | Fix |
|---|---|
| `vendor/autoload.php` not found | Run step 3 |
| `Ollama error (HTTP 404)` | The model is missing: run step 4 |
| Database connection refused | PostgreSQL is still starting: wait a few seconds and try again |
| Search returns no results | Run step 6 |
| Claude Desktop cannot connect | Check that `rag-php` is running with `docker ps` |

## Security note

The database password in `docker-compose.yml` is a sample for local use only. Change it before running this anywhere else.
