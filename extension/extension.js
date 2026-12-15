const vscode = require('vscode');
const http = require('http');
const fs = require('fs');
const path = require('path');
const crypto = require('crypto');

const CATEGORIES = [
    { type: 'dump', label: 'Dumps', icon: 'symbol-variable' },
    { type: 'query', label: 'Queries', icon: 'database' },
    { type: 'log', label: 'Logs', icon: 'output' },
    { type: 'request', label: 'Requests', icon: 'globe' },
    { type: 'job', label: 'Jobs', icon: 'tasklist' },
    { type: 'exception', label: 'Erros', icon: 'error' },
];

let server = null;
let statusItem = null;
let treeView = null;
let detail = null; // { panel, ready, pending }
let items = [];
let unseen = 0;
let refreshTimer = null;

const emitter = new vscode.EventEmitter();

function activate(context) {
    statusItem = vscode.window.createStatusBarItem(vscode.StatusBarAlignment.Right, 10);
    statusItem.command = 'larabugLens.open';
    context.subscriptions.push(statusItem);

    treeView = vscode.window.createTreeView('larabugLens.items', {
        treeDataProvider: new LensTree(),
    });
    context.subscriptions.push(treeView);
    context.subscriptions.push(
        treeView.onDidChangeVisibility((e) => {
            if (e.visible) {
                unseen = 0;
                updateBadge();
            }
        }),
    );

    context.subscriptions.push(
        vscode.commands.registerCommand('larabugLens.open', () => vscode.commands.executeCommand('workbench.view.extension.larabugLens')),
        vscode.commands.registerCommand('larabugLens.clear', () => {
            items = [];
            unseen = 0;
            updateBadge();
            refresh();
            updateStatus();
        }),
        vscode.commands.registerCommand('larabugLens.show', (id) => {
            const item = items.find((i) => i.id === id);
            if (item) showDetail(context, item, false);
        }),
        vscode.commands.registerCommand('larabugLens.copy', (node) => {
            if (node && node.item) vscode.env.clipboard.writeText(copyText(node.item));
        }),
        vscode.commands.registerCommand('larabugLens.openSource', (node) => {
            if (node && node.item) openFile(node.item.file, node.item.line);
        }),
    );

    startServer(context);
}

// ---------- Árvore ----------

class LensTree {
    constructor() {
        this.onDidChangeTreeData = emitter.event;
    }

    getTreeItem(node) {
        return node.treeItem;
    }

    getChildren(node) {
        if (!node) {
            return CATEGORIES.map((cat) => {
                const count = items.filter((i) => i.type === cat.type).length;
                const ti = new vscode.TreeItem(
                    cat.label,
                    count ? vscode.TreeItemCollapsibleState.Expanded : vscode.TreeItemCollapsibleState.None,
                );
                ti.id = 'cat-' + cat.type;
                ti.description = String(count);
                ti.iconPath = new vscode.ThemeIcon(cat.icon);
                ti.contextValue = 'category';
                return { treeItem: ti, type: cat.type };
            });
        }

        if (node.type) {
            return items
                .filter((i) => i.type === node.type)
                .reverse()
                .map((item) => ({ treeItem: itemTreeItem(item), item }));
        }

        return [];
    }
}

function oneLine(text, max = 90) {
    const t = String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
    return t.length > max ? t.slice(0, max - 1) + '…' : t;
}

function summarize(v) {
    if (v === null || v === undefined) return 'null';
    if (typeof v !== 'object') return typeof v === 'string' ? `"${v}"` : String(v);
    if (v.__type === 'array') return `array (${v.__count})`;
    if (v.__type === 'object') return v.__class || 'object';
    return v.__type || '…';
}

function relPath(item) {
    if (!item.file) return '';
    const base = item.project && item.file.startsWith(item.project) ? item.file.slice(item.project.length + 1) : item.file;
    return item.line ? `${base}:${item.line}` : base;
}

function itemTreeItem(item) {
    const m = item.meta || {};
    const time = new Date(item.time * 1000).toLocaleTimeString();
    let label;
    let desc = time;
    let icon = 'circle-outline';

    switch (item.type) {
        case 'query':
            label = oneLine(m.sql);
            desc = `${m.time} ms · ${time}`;
            icon = m.time >= 100 ? 'warning' : 'database';
            break;
        case 'log':
            label = oneLine(m.message);
            desc = `${m.level} · ${time}`;
            icon = ['error', 'critical', 'alert', 'emergency'].includes(m.level) ? 'error' : m.level === 'warning' ? 'warning' : 'info';
            break;
        case 'request':
            label = `${m.method} ${oneLine((m.url || '').replace(/^https?:\/\/[^/]+/, ''), 70)}`;
            desc = `${m.status} · ${m.duration != null ? m.duration + ' ms · ' : ''}${time}`;
            icon = m.status >= 500 ? 'error' : m.status >= 400 ? 'warning' : 'globe';
            break;
        case 'job':
            label = String(m.name || '').split('\\').pop();
            desc = `${m.status} · ${time}`;
            icon = m.status === 'failed' ? 'error' : 'pass';
            break;
        case 'exception':
            label = `${String(m.class || '').split('\\').pop()}: ${oneLine(m.message, 70)}`;
            icon = 'bug';
            break;
        default:
            label = oneLine(summarize(item.value));
            icon = 'symbol-variable';
    }

    const ti = new vscode.TreeItem(label, vscode.TreeItemCollapsibleState.None);
    ti.id = item.id;
    ti.description = desc;
    ti.iconPath = new vscode.ThemeIcon(icon);
    ti.tooltip = new vscode.MarkdownString().appendText(`${item.type} · ${time}${item.file ? '\n' + relPath(item) : ''}`);
    ti.contextValue = item.file ? 'item-source' : 'item';
    ti.command = { command: 'larabugLens.show', title: 'Mostrar', arguments: [item.id] };
    return ti;
}

function copyText(item) {
    const m = item.meta || {};
    if (item.type === 'query') return m.sql || '';
    if (item.type === 'log') return m.message || '';
    return JSON.stringify(item.meta || item.value, null, 2);
}

function refresh() {
    if (refreshTimer) return;
    refreshTimer = setTimeout(() => {
        refreshTimer = null;
        emitter.fire();
    }, 100);
}

function updateBadge() {
    if (!treeView) return;
    treeView.badge = unseen ? { value: unseen, tooltip: `${unseen} novo(s)` } : undefined;
}

// ---------- Detalhe (área do editor) ----------

function showDetail(context, item, auto) {
    if (!detail) {
        const panel = vscode.window.createWebviewPanel(
            'larabugLensDetail',
            'Lens',
            { viewColumn: vscode.ViewColumn.Beside, preserveFocus: auto },
            { enableScripts: true, retainContextWhenHidden: true },
        );
        panel.webview.html = fs
            .readFileSync(path.join(context.extensionPath, 'media', 'detail.html'), 'utf8')
            .replace(/__NONCE__/g, crypto.randomBytes(16).toString('hex'));
        detail = { panel, ready: false, pending: item };

        panel.webview.onDidReceiveMessage((msg) => {
            if (msg.type === 'ready') {
                detail.ready = true;
                if (detail.pending) panel.webview.postMessage({ type: 'show', item: detail.pending });
            } else if (msg.type === 'open') {
                openFile(msg.file, msg.line);
            } else if (msg.type === 'copy') {
                vscode.env.clipboard.writeText(String(msg.text || ''));
            }
        });
        panel.onDidDispose(() => {
            detail = null;
        });
    } else {
        detail.pending = item;
        if (detail.ready) detail.panel.webview.postMessage({ type: 'show', item });
        detail.panel.reveal(undefined, true);
    }

    detail.panel.title = `Lens · ${item.type}`;
}

// ---------- Servidor local ----------

function startServer(context) {
    const port = vscode.workspace.getConfiguration('larabugLens').get('port', 9292);

    server = http.createServer((req, res) => {
        if (req.method !== 'POST' || req.url !== '/dump') {
            res.writeHead(404).end();
            return;
        }

        // O navegador sempre manda Origin em POST entre origens: recusa páginas web.
        const isJson = String(req.headers['content-type'] || '').startsWith('application/json');
        if (req.headers.origin || !isJson) {
            res.writeHead(403).end();
            return;
        }

        let body = '';
        req.on('data', (chunk) => {
            body += chunk;
            if (body.length > 5 * 1024 * 1024) req.destroy();
        });
        req.on('end', () => {
            try {
                handleItem(context, JSON.parse(body));
                res.writeHead(204).end();
            } catch {
                res.writeHead(400).end();
            }
        });
    });

    server.on('error', (err) => {
        vscode.window.showWarningMessage(`Larabug Lens: não foi possível abrir a porta ${port} (${err.code}).`);
        statusItem.text = '$(error) Lens';
        statusItem.show();
    });

    // Somente loopback: nada fora da máquina consegue enviar dados.
    server.listen(port, '127.0.0.1', updateStatus);
    context.subscriptions.push({ dispose: () => server && server.close() });
}

function handleItem(context, item) {
    const max = vscode.workspace.getConfiguration('larabugLens').get('maxDumps', 500);
    item.type = item.type || 'dump';
    items.push(item);
    if (items.length > max) items.shift();

    if (!treeView.visible) {
        unseen++;
        updateBadge();
    }
    refresh();
    updateStatus();

    const auto = vscode.workspace.getConfiguration('larabugLens').get('autoOpen', true);
    if (auto && item.type === 'dump') showDetail(context, item, true);
}

function updateStatus() {
    const port = vscode.workspace.getConfiguration('larabugLens').get('port', 9292);
    statusItem.text = `$(search) Lens ${items.length}`;
    statusItem.tooltip = `Larabug Lens escutando em 127.0.0.1:${port}`;
    statusItem.show();
}

async function openFile(file, line) {
    if (!file) return;
    try {
        const doc = await vscode.workspace.openTextDocument(file);
        const pos = new vscode.Position(Math.max((line || 1) - 1, 0), 0);
        await vscode.window.showTextDocument(doc, {
            viewColumn: vscode.ViewColumn.One,
            selection: new vscode.Range(pos, pos),
        });
    } catch {
        vscode.window.showWarningMessage(`Larabug Lens: arquivo não encontrado (${file}).`);
    }
}

function deactivate() {
    if (server) server.close();
}

module.exports = { activate, deactivate };
