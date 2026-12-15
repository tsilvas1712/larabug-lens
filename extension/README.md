# Larabug Lens

Veja o que sua aplicação Laravel está fazendo sem sair do VS Code.

- **Dumps** com `lens($variavel)`
- **Queries** com os bindings preenchidos e o tempo de execução
- **Logs**, **requests**, **jobs** e **erros**

Clique no ícone na barra lateral, escolha um item e o detalhe abre no editor. O arquivo e a linha de origem abrem com um clique.

## Instalação no Laravel

A extensão depende do pacote PHP `thiago/larabug-lens`, que envia os eventos. O repositório dele é privado: é preciso ter acesso.

```bash
composer config repositories.lens vcs git@github.com:tsilvas1712/larabug-lens.git
composer require --dev thiago/larabug-lens:dev-main
```

```php
lens($user);
```

Queries, logs, requests e jobs são capturados automaticamente quando `APP_ENV=local`.

| Variável | Padrão | Função |
| --- | --- | --- |
| `LENS_WATCH` | ligado em `local` | Liga ou desliga a captura automática |
| `LENS_WATCHERS` | `queries,logs,requests,jobs` | O que capturar |
| `LENS_HOST` / `LENS_PORT` | `127.0.0.1` / `9292` | Destino do envio |

## Configurações

- `larabugLens.port`: porta local de escuta (padrão 9292)
- `larabugLens.maxDumps`: itens mantidos em memória (padrão 500)
- `larabugLens.autoOpen`: abre o detalhe quando chega um dump

## Privacidade

Os dados ficam na sua máquina: a extensão escuta apenas em `127.0.0.1`, mantém tudo em memória e não envia nada para fora. Use o pacote como dependência de desenvolvimento.
