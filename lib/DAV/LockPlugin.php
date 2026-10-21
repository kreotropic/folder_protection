<?php
declare(strict_types=1);

namespace OCA\FolderProtection\DAV;

use OCA\DAV\Connector\Sabre\Node;
use OCA\FolderProtection\ProtectionChecker;
use OCP\IL10N;
use Sabre\DAV\Server;
use Sabre\DAV\ServerPlugin;
use Sabre\DAV\PropFind;
use Sabre\DAV\Locks\LockInfo;
use Sabre\DAV\Xml\Response\MultiStatus;
use Psr\Log\LoggerInterface;

/**
 * Plugin WebDAV que implementa bloqueio de lock/unlock para pastas protegidas.
 * 
 * Estratégia:
 * 1. Bloqueia tentativas de LOCK em pastas protegidas (com exceção 403)
 * 2. Bloqueia tentativas de UNLOCK em pastas protegidas (com exceção 403)
 * 3. Reporta propriedades customizadas que indicam proteção 
 * 4. Usa o namespace Nextcloud para máxima compatibilidade
 * 
 * Windows, macOS e clientes WebDAV:
 * - Veem que a pasta está protegida
 * - Recebem 403 se tentarem lock/unlock
 * - Sem necessidade de restaurar a pasta depois
 */
class LockPlugin extends ServerPlugin {
    use GroupFolderStorageTrait;

    private ProtectionChecker $protectionChecker;
    private LoggerInterface $logger;
    private IL10N $l10n;
    private ?Server $server = null;

    public function __construct(
        ProtectionChecker $protectionChecker,
        LoggerInterface $logger,
        IL10N $l10n
    ) {
        $this->protectionChecker = $protectionChecker;
        $this->logger = $logger;
        $this->l10n = $l10n;
    }

    public function initialize(Server $server): void {
        $this->server = $server;
        
        // Handlers para interceptar operações de lock
        $server->on('beforeLock', [$this, 'beforeLock'], 5);   // Prioridade alta - antes do ProtectionPlugin
        $server->on('beforeUnlock', [$this, 'beforeUnlock'], 5);
        
        // Handler para PROPFIND - reportar locks nas propriedades
        $server->on('propFind', [$this, 'propFind']);
        
        $this->logger->debug('FolderProtection: Lock plugin initialized');
    }

    /**
     * Intercepta tentativas de LOCK - bloqueia locks em pastas protegidas
     */
    public function beforeLock(string $uri, LockInfo $lock): void {
        try {
            foreach ($this->getInternalPathCandidates($uri) as $path) {
                if ($this->protectionChecker->isProtected($path)) {
                    $info   = $this->protectionChecker->getProtectionInfo($path);
                    $reason = !empty($info['reason']) ? (string)$info['reason'] : $this->l10n->t('Protected by server policy');
                    $this->logger->warning("FolderProtection Lock: Blocking LOCK attempt on protected: $path");
                    $this->setResponseHeaders('lock', $reason);
                    throw new \Sabre\DAV\Exception\Forbidden($this->l10n->t('The folder "%1$s" is protected: %2$s', [basename($uri), $reason]));
                }
            }
        } catch (\Sabre\DAV\Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('FolderProtection Lock: Error in beforeLock', ['error' => $e->getMessage()]);
            throw new \Sabre\DAV\Exception\InternalServerError($this->l10n->t('The protection check failed.'));
        }
    }

    public function beforeUnlock(string $uri, LockInfo $lock): void {
        try {
            foreach ($this->getInternalPathCandidates($uri) as $path) {
                if ($this->protectionChecker->isProtected($path)) {
                    $this->logger->warning("FolderProtection Lock: Blocking UNLOCK attempt on protected: $path");
                    throw new \Sabre\DAV\Exception\Forbidden($this->l10n->t('Protected folders cannot be unlocked: the server keeps them locked.'));
                }
            }
        } catch (\Sabre\DAV\Exception $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('FolderProtection Lock: Error in beforeUnlock', ['error' => $e->getMessage()]);
            throw new \Sabre\DAV\Exception\InternalServerError($this->l10n->t('The protection check failed.'));
        }
    }

    public function propFind(PropFind $propFind, \Sabre\DAV\INode $node): void {
        try {
            $candidates = $this->getNodePathCandidates($node);
            if (empty($candidates)) {
                return;
            }

            $protectedPath = '';
            $info          = null;
            foreach ($candidates as $path) {
                if ($this->protectionChecker->isProtected($path)) {
                    $protectedPath = $path;
                    $info          = $this->protectionChecker->getProtectionInfo($path);
                    break;
                }
            }
            if ($protectedPath === '') {
                return;
            }

            $reason = $info['reason'] ?? 'Protected by server policy';
            $propFind->handle('{http://nextcloud.org/ns}is-locked', 'true');
            $propFind->handle('{http://nextcloud.org/ns}lock-reason', $reason);
            $this->logger->debug("FolderProtection Lock: Reported lock status for: $protectedPath");
        } catch (\Throwable $e) {
            $this->logger->error('FolderProtection Lock: Error in propFind', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Resolves a URI to all path candidates (both formats), with fallback.
     * Node-based resolution is shared via GroupFolderStorageTrait::getNodePathCandidates().
     */
    private function getInternalPathCandidates(string $uri): array {
        try {
            if ($this->server) {
                $node = $this->server->tree->getNodeForPath($uri);
                $candidates = $this->getNodePathCandidates($node);
                if (!empty($candidates)) {
                    return $candidates;
                }
            }
        } catch (\Exception $e) {
            // node not found — fallback below
        }

        // Strip the username from 'files/{username}/inner/path' to match DB format
        $candidates = [urldecode($uri)];
        if (preg_match('#^files/[^/]+/(.+)$#', $uri, $m)) {
            $inner        = $m[1];
            $candidates[] = 'files/' . $inner;
            $candidates[] = $inner;
        }
        return array_unique(array_filter($candidates));
    }

    /**
     * Define headers HTTP para resposta
     */
    private function setResponseHeaders(string $action, string $reason): void {
        if ($this->server) {
            $this->server->httpResponse->setHeader('X-NC-Folder-Protected', 'true');
            $this->server->httpResponse->setHeader('X-NC-Protection-Action', $action);
            $this->server->httpResponse->setHeader('X-NC-Protection-Reason', $reason);
        }
    }

    public function getPluginName(): string {
        return 'folder-protection-lock';
    }

    public function getFeatures(): array {
        return ['folder-protection-lock'];
    }
}
