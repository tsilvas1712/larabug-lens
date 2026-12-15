# Larabug Lens

Dumps, queries, logs, requests, jobs e erros do Laravel direto no VS Code.

```
Laravel (php/) ──POST JSON──▶ 127.0.0.1:9292 ──▶ extensão (extension/) ──▶ VS Code
```

Instalação e uso: veja [extension/README.md](extension/README.md).

## Desenvolvimento

Extensão: abra `extension/` no VS Code e pressione `F5`. Para empacotar:

```bash
cd extension
npx @vscode/vsce package --no-dependencies
```

Pacote PHP a partir de um clone local, no `composer.json` do projeto Laravel (não commitar esse caminho):

```json
"repositories": [{ "type": "path", "url": "/caminho/para/larabug-lens/php" }]
```
