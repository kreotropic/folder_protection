<?php

/**
 * ProtectionChecker
 *
 * Responsável por toda a lógica de verificação de proteção de pastas.
 *
 * Integração:
 * - Usado por plugins DAV, wrappers de storage e outros componentes para decidir se um path está protegido.
 * - Usa cache distribuída (via ICacheFactory) para acelerar verificações e reduzir load na base de dados.
 * - Consulta a tabela `folder_protection` para paths protegidos.
 *
 * Métodos principais:
 * - `isProtected($path)`: verifica proteção exacta (com cache).
 * - `isProtectedOrParentProtected($path)`: verifica proteção no path e em todos os pais.
 * - `isAnyProtectedWithBasename($basename)`: heurística para evitar operações copy-then-delete.
 * - `getProtectedFolders()`: devolve todos os paths protegidos (com cache).
 * - `normalizePath($path)`: normaliza paths para formato canónico.
 *
 * Notas:
 * - O uso de cache é fundamental para performance, especialmente em ambientes com muitos acessos DAV.
 * - O método `isAnyProtectedWithBasename` é uma heurística para bloquear operações "espertas" de clientes desktop.
 */

namespace OCA\FolderProtection;

use OCP\IDBConnection;
use OCP\ICacheFactory;
use OCP\ICache;

class ProtectionChecker {

    private IDBConnection $db;
    private ICache $cache;

    public function __construct(IDBConnection $db, ICacheFactory $cacheFactory) {
        $this->db = $db;
        // Cria uma cache distribuída específica para a app (namespace 'folder_protection').
        // Isto permite partilhar cache entre múltiplos nós/servidores.
        $this->cache = $cacheFactory->createDistributed('folder_protection');
    }

    /**
     * Verifica se um path está protegido (exact match)
     */
    public function isProtected(string $path): bool {
        $path = $this->normalizePath($path);
        // Verifica se o path está protegido (exact match). Usa cache para acelerar.

        // Check cache first
        $cacheKey = 'protected_' . md5($path);
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            // Cache hit: devolve resultado imediatamente.
            return (bool)$cached;
        }

        // Check database
        $result = $this->checkDatabaseExact($path);

        // Cache result for 5 minutes
        $this->cache->set($cacheKey, $result ? 1 : 0, 300);

        return $result;
    }

    /**
     * Check if a path or any of its parent paths are protected
     */
    public function isProtectedOrParentProtected(string $path): bool {
        $path = $this->normalizePath($path);

        // Check the path itself first
        if ($this->isProtected($path)) {
            return true;
        }

        // Check ancestor paths (e.g. /a/b/c → /a, /a/b).
        // We stop one segment short of the full path because that was already checked above.
        $parts = explode('/', trim($path, '/'));
        array_pop($parts); // drop last segment to avoid re-checking $path
        $currentPath = '';

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            $currentPath .= '/' . $part;
            if ($this->isProtected($currentPath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Get all protected folders from database
     */
    public function getProtectedFolders(): array {
        $cacheKey = 'all_protected_folders';
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            // Cache hit: devolve lista de paths protegidos
            return json_decode($cached, true);
        }

        $qb = $this->db->getQueryBuilder();
        $qb->select('path')
           ->from('folder_protection');

        $result = $qb->executeQuery();
        $folders = [];
        while ($row = $result->fetch()) {
            $folders[] = $row['path'];
        }
        $result->closeCursor();

        // Cache for 5 minutes
        $this->cache->set($cacheKey, json_encode($folders), 300);

        return $folders;
    }

    /**
     * Verifica se existe uma entrada EXACTA na tabela folder_protection.
     * Usa path_hash (MD5 do path normalizado) para o lookup — o índice único
     * está em path_hash, não em path, para contornar o limite de 3072 bytes
     * do InnoDB em MySQL/MariaDB com utf8mb4.
     */
    private function checkDatabaseExact(string $path): bool {
        $qb = $this->db->getQueryBuilder();
        $qb->select('id')
           ->from('folder_protection')
           ->where($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5($path))));

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        return $row !== false && $row !== null;
    }

    /**
     * Normaliza paths usados na DB: remove slashes redundantes e garante leading slash.
     * Ex: "" -> "/", "foo/bar" -> "/foo/bar"
     */
    public function normalizePath(string $path): string {
        // Colapsa barras duplicadas para que '/a//b' e '/a/b' produzam o mesmo
        // path_hash. Sem isto, um path com '//' introduzido pelo admin geraria um
        // hash que a camada DAV (que vê paths internos já limpos) nunca corresponde.
        // Alinhado com a normalização do lado JS (folder-protection-ui.js).
        $collapsed = preg_replace('#/+#', '/', $path);
        $trimmed = trim($collapsed, '/');
        if ($trimmed === '') {
            return '/';
        }
        // Garante que todos os paths têm um único slash inicial e nenhum final
        return '/' . $trimmed;
    }


    /**
 * Get detailed protection info for a path
 * @param string $path
 * @return array|null ['id', 'path', 'reason', 'created_by', 'created_at'] ou null
 */
    public function getProtectionInfo(string $path): ?array {
        $path = $this->normalizePath($path);
        
        // Check cache first.
        // We store false for "not found" and array for "found" — we cannot use
        // `$cached ?: null` because false ?: null = null (false negative on cache hit).
        $cacheKey = 'folder_protection_info_' . md5($path);
        $cached = $this->cache->get($cacheKey);
        if ($cached !== null) {
            return $cached === false ? null : $cached;
        }

        // Query database
        $qb = $this->db->getQueryBuilder();
        $qb->select('*')
            ->from('folder_protection')
            ->where($qb->expr()->eq('path_hash', $qb->createNamedParameter(md5($path))));

        $result = $qb->executeQuery();
        $row = $result->fetch();
        $result->closeCursor();

        $this->cache->set($cacheKey, $row ?: false, 300); // 5 min

        return $row ?: null;
    }

    /**
     * Verifica se algum path protegido é descendente directo de $path.
     * Útil para bloquear a eliminação/movimento de uma pasta pai quando
     * uma das suas subpastas está protegida.
     * Ex: se '/files/A/B/C' está protegido, hasProtectedDescendant('/files/A') → true
     */
    public function hasProtectedDescendant(string $path): bool {
        $normalizedPath = $this->normalizePath($path);

        // Se o caminho for a raiz, qualquer proteção existente é uma descendente.
        if ($normalizedPath === '/') {
            return !empty($this->getProtectedFolders());
        }

        // Prefix-match sobre a lista já em cache em vez de um LIKE por chamada.
        // Motivo: isto passou a correr no PROPFIND, uma vez por nó listado — uma
        // query por ficheiro numa pasta grande era insustentável. A lista é
        // invalidada por clearCacheForPath() em qualquer protect/unprotect, tal como
        // isProtected(), por isso não fica mais desactualizada do que já ficava.
        // Bónus: comparar strings em PHP dispensa o escape dos wildcards do LIKE,
        // onde um '_' no nome da pasta dava falsos positivos.
        $prefix = rtrim($normalizedPath, '/') . '/';

        foreach ($this->getProtectedFolders() as $protectedPath) {
            if (str_starts_with($this->normalizePath($protectedPath), $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Protected folders that strictly contain $path (the path itself excluded), nearest
     * first. Used by the mass deletion guard, which counts deletions per protected
     * folder. Prefix match over the cached list, like hasProtectedDescendant().
     *
     * @return list<string> normalised paths
     */
    public function getProtectedAncestors(string $path): array {
        $path = $this->normalizePath($path);
        $ancestors = [];
        foreach ($this->getProtectedFolders() as $protectedPath) {
            $protectedPath = $this->normalizePath($protectedPath);
            if ($protectedPath !== '/' && str_starts_with($path, $protectedPath . '/')) {
                $ancestors[] = $protectedPath;
            }
        }
        usort($ancestors, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));
        return $ancestors;
    }

    /**
     * Returns true if ANY protected folder has the given basename.
     * Used by beforeBind to block creation of a folder whose name matches a protected
     * folder at a different location (prevents orphaned stepping-stone folders from
     * desktop clients that pre-create the destination before sending MOVE).
     *
     * Uses the cached folder list so the cost is negligible after the first call.
     */
    public function isAnyProtectedWithBasename(string $basename): bool {
        if ($basename === '') {
            return false;
        }
        foreach ($this->getProtectedFolders() as $path) {
            if (basename($this->normalizePath($path)) === $basename) {
                return true;
            }
        }
        return false;
    }

    /**
     * Verifica se deve enviar notificação (Rate Limiting)
     * Evita spam de notificações para a mesma pasta/ação num curto período.
     * TTL: 30 minutos (1800 segundos)
     */
    public function shouldNotify(string $path, string $action): bool {
        $cacheKey = 'notification_sent_' . md5($path) . '_' . $action;
        
        if ($this->cache->get($cacheKey)) {
            return false;
        }
        
        $this->cache->set($cacheKey, 1, 1800);
        return true;
    }

    /**
     * Limpa as entradas de cache relacionadas com um path específico.
     * Chamado após protect/unprotect para invalidar apenas o necessário,
     * sem afetar entradas de outros paths ou rate limiting de notificações.
     */
    public function clearCacheForPath(string $path): void {
        $path = $this->normalizePath($path);
        $this->cache->remove('protected_' . md5($path));
        $this->cache->remove('folder_protection_info_' . md5($path));
        $this->cache->remove('all_protected_folders');
        $this->cache->remove('api_status_response');
    }

    /**
     * Limpa toda a cache da aplicação (incluindo rate limiting de notificações).
     * Usar apenas quando necessário (ex: comando occ cache:clear).
     */
    public function clearCache(): void {
        $this->cache->clear();
    }
}