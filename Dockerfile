# ==========================================================================
# Dockerfile: the recipe for the "rag-php" container image.
# Docker rule: a comment must be on its own line starting with "#".
# A "#" written after an instruction would become part of that instruction,
# so every explanation here sits on the line(s) just above the line it explains.
# ==========================================================================

# Start from the official PHP 8.3 command-line image.
# Why "cli": we only run scripts (index.php, ask.php, rag-server.php), no web server.
# It already includes the curl extension, which lib.php uses to call Ollama.
FROM php:8.3-cli

# libpq-dev + pdo_pgsql: PostgreSQL · poppler-utils: pdftotext · git + unzip: needed by Composer
# The RUN below is ONE command split over 3 lines (each "\" means "continues on the next line"):
#   line 1: refresh the package list, then install:
#             libpq-dev     = PostgreSQL client library, needed to build pdo_pgsql
#             poppler-utils = gives "pdftotext" and "pdfinfo" to read PDF text page by page
#             git, unzip    = Composer needs them to download and unpack the MCP SDK
#   line 2: build PHP's PostgreSQL driver (PDO), so PHP can talk to rag-db
#   line 3: delete the downloaded package lists to keep the image small
RUN apt-get update && apt-get install -y libpq-dev poppler-utils git unzip \
 && docker-php-ext-install pdo_pgsql \
 && rm -rf /var/lib/apt/lists/*

# Copy the Composer program out of the official composer:2 image into ours.
# Why: so we can run "composer require mcp/sdk" inside this container.
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# Make /app the folder every command starts in.
# Why: docker-compose mounts the project at /app, so "php ask.php" works without a path.
WORKDIR /app
