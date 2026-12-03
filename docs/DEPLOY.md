# Guia de publicação do AlpDesk

Este guia usa **Ubuntu 24.04 + Nginx + PHP 8.3 + MariaDB**. Se o servidor ficar dentro da empresa, leia também a seção 9.
Troque `helpdesk.suaempresa.com.br` pelo seu endereço e `seu@email.com.br` pelo e-mail do administrador.

> Antes de qualquer coisa: o repositório do GitHub precisa ser **privado** e **não pode conter** o `.env`, o banco ou as imagens dos chamados (seção 1).

## 1. Tirar as imagens dos chamados do Git

As imagens antigas estão em `public/img/tasks` e foram versionadas. No seu computador:

```
git rm -r --cached public/img/tasks
git add .gitignore public/img/tasks/.htaccess
git commit -m "Remove uploads do repositório"
```

Se o repositório tem **um único commit**, use `git commit --amend` em vez do commit acima e depois `git push --force`.
Se tem mais commits, as imagens continuam no histórico: apague o repositório e crie outro, ou limpe o histórico.
Se o repositório já foi público em algum momento, considere que as imagens foram expostas.

## 2. Preparar o servidor

```
sudo apt update && sudo apt upgrade -y
sudo apt install -y nginx mariadb-server unzip git composer \
  php8.3-fpm php8.3-cli php8.3-mysql php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-gd php8.3-intl php8.3-bcmath
```

Edite `/etc/php/8.3/fpm/php.ini` e confira estas linhas (depois: `sudo systemctl restart php8.3-fpm`):

```
expose_php = Off
display_errors = Off
upload_max_filesize = 200M
post_max_size = 256M
max_input_time = 300
max_execution_time = 300
```

Firewall e acesso:

```
sudo ufw allow OpenSSH
sudo ufw allow 'Nginx Full'
sudo ufw enable
```

No `/etc/ssh/sshd_config`, use `PasswordAuthentication no` (entrada só por chave) e `PermitRootLogin no`.

## 3. Banco de dados

```
sudo mysql_secure_installation
sudo mysql
```

Dentro do MySQL (troque a senha por uma forte):

```
CREATE DATABASE alpdesk CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'alpdesk'@'localhost' IDENTIFIED BY 'SENHA-FORTE-AQUI';
GRANT ALL PRIVILEGES ON alpdesk.* TO 'alpdesk'@'localhost';
FLUSH PRIVILEGES;
```

O banco deve aceitar conexões só da própria máquina (`bind-address = 127.0.0.1`, que é o padrão).

## 4. Código e configuração

```
sudo mkdir -p /var/www/alpdesk && sudo chown $USER:www-data /var/www/alpdesk
git clone SEU-REPOSITORIO-PRIVADO /var/www/alpdesk
cd /var/www/alpdesk
composer install --no-dev --optimize-autoloader
cp .env.production.example .env
nano .env                      # preencha APP_URL, banco e e-mail
php artisan key:generate
chmod 640 .env && sudo chown $USER:www-data .env
sudo chown -R $USER:www-data storage bootstrap/cache
sudo chmod -R ug+rwX storage bootstrap/cache
```

O front (`public/build`) não vai para o Git. No seu computador rode `npm ci && npm run build` e envie a pasta:

```
scp -r public/build usuario@servidor:/var/www/alpdesk/public/
```

## 5. Banco, imagens e dados iniciais

Se você já tem dados no Laragon, exporte o banco (`mysqldump`) e importe no servidor, e copie a pasta `public/img/tasks`
para `/var/www/alpdesk/public/img/tasks` antes do passo das imagens.

```
php artisan migrate --force
php artisan alpdesk:migrar-imagens --simular     # confira o que será movido
php artisan alpdesk:migrar-imagens               # move para storage/app/private/task-images
php artisan alpdesk:importar-equipamentos --simular
php artisan alpdesk:importar-equipamentos
php artisan alpdesk:admin seu@email.com.br        # a conta precisa existir (crie com tinker, seeder ou importando o banco)
php artisan optimize
```

Depois da migração, apague o que sobrou em `public/img/tasks` (menos o `.htaccess`).
Se o comando avisar de arquivos em **quarentena**, eles não eram imagens: não os abra nem os devolva à pasta pública.

## 6. Nginx e HTTPS

```
sudo cp docs/nginx.conf.example /etc/nginx/sites-available/alpdesk
sudo nano /etc/nginx/sites-available/alpdesk     # ajuste o domínio e o caminho
sudo ln -s /etc/nginx/sites-available/alpdesk /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo apt install -y certbot python3-certbot-nginx
sudo certbot --nginx -d helpdesk.suaempresa.com.br
```

O DNS do domínio precisa apontar para o servidor antes do `certbot`.

## 7. Backups

```
sudo mkdir -p /var/backups/alpdesk && sudo chown $USER /var/backups/alpdesk
sudo apt install -y rclone
crontab -e
# 0 2 * * * /var/www/alpdesk/scripts/backup.sh >> /var/backups/alpdesk/backup.log 2>&1
```

O backup guarda 14 dias de banco e imagens no servidor e envia uma cópia para o Google Drive
(pasta `AlpDesk-Backups`, mantém 30 dias). Ajustes por variável: `KEEP_DAYS`, `RCLONE_REMOTE`, `REMOTE_KEEP_DAYS`.

Configurar o Google Drive no servidor (ele não tem navegador):
1. No seu PC Windows (onde o rclone já está configurado), rode `rclone authorize "drive"` e faça login.
2. Copie o texto `{"access_token":...}` que aparece.
3. No servidor, rode `rclone config` → `n` (novo) → nome `gdrive` → tipo `drive` → escopo `drive.file`
   → responda `n` em "Use web browser" e cole o texto do passo 2.
4. Teste: `./scripts/backup.sh` e confira a pasta `AlpDesk-Backups` no Drive.

Teste a restauração de vez em quando: `gunzip < db_AAAA-MM-DD_HHMM.sql.gz | mysql -u alpdesk -p alpdesk_teste` (em um banco de teste).

Guarde uma cópia do `.env` de produção (tem a `APP_KEY`) num gerenciador de senhas. Ela **não** vai no backup,
e sem ela os códigos de dois fatores restaurados deixam de funcionar.

### No Laragon (fase de testes)

`scripts/backup-windows.ps1` faz o mesmo no Windows: grava em `C:\laragon\backups\alpdesk` e envia para o Drive.
Agendar todo dia às 17:30 (o PC e o MySQL do Laragon precisam estar ligados):

```
schtasks /Create /TN "AlpDesk Backup" /SC DAILY /ST 17:30 /TR "powershell -NoProfile -ExecutionPolicy Bypass -File C:\laragon\www\alpdesk\scripts\backup-windows.ps1"
```

## 8. Atualizações

### À mão

```
cd /var/www/alpdesk && npm ci && npm run build && ./scripts/deploy.sh
```

### Publicação automática (GitHub Actions)

Depois de configurada, basta `git push` no `master`: a pipeline **Testes** roda e, se ficar verde,
a pipeline **Publicar** (`.github/workflows/deploy.yml`) atualiza o servidor sozinha.
Teste vermelho = nada é publicado.

1. **No servidor**, como o usuário que publica (ex.: `alpdesk`), crie uma chave só para o GitHub:
   ```
   ssh-keygen -t ed25519 -C "github-actions-alpdesk" -f ~/.ssh/github_deploy -N ""
   cat ~/.ssh/github_deploy.pub >> ~/.ssh/authorized_keys
   cat ~/.ssh/github_deploy        # chave PRIVADA: copie tudo, inclusive as linhas BEGIN/END
   ```
2. **No seu computador**, pegue a impressão digital do servidor:
   ```
   ssh-keyscan IP_DO_SERVIDOR
   ```
3. **No GitHub** (Settings > Secrets and variables > Actions):
   - *Secrets*: `DEPLOY_SSH_KEY` (a chave privada do passo 1) e `DEPLOY_KNOWN_HOSTS` (o resultado do passo 2).
   - *Variables*: `DEPLOY_HOST` (IP), `DEPLOY_USER` (ex.: `alpdesk`), `DEPLOY_PATH` (ex.: `/var/www/alpdesk`)
     e `DEPLOY_URL` (ex.: `https://portal.suaempresa.com.br`).
4. Apague a chave privada do servidor depois de copiar: `rm ~/.ssh/github_deploy` (a pública continua no `authorized_keys`).
5. Opcional: em Settings > Environments > `producao`, marque "Required reviewers" para o GitHub pedir
   a sua aprovação antes de cada publicação.

Para publicar de novo sem mudar código: aba Actions > Testes > Run workflow (no `master`).

### Auditoria mensal

A pipeline **Dependências** (`.github/workflows/dependencias.yml`) roda todo dia 1º e quando o
`composer.lock`/`package-lock.json` muda. Se achar falha de segurança, o GitHub manda e-mail.
Para corrigir: `composer audit` no Laragon, atualizar a biblioteca, `php artisan test`, commit.

## 9. Servidor dentro da empresa (Cloudflare Tunnel + Access)

Boa opção quando os dados dos chamados não devem ir para uma nuvem de terceiros e as lojas precisam acessar de fora:

1. Coloque o domínio no Cloudflare (conta gratuita).
2. No servidor, instale o `cloudflared` e crie um túnel apontando para `http://localhost:80`.
3. Deixe o Nginx escutando só em `127.0.0.1` (`listen 127.0.0.1:80;`). Nada fica exposto no roteador.
4. No painel Zero Trust, crie uma aplicação **Access** para o endereço do túnel e permita só os e-mails da empresa.
   O plano gratuito cobre até 50 usuários.
5. No `.env`: `APP_URL=https://...` e `FORCE_HTTPS=true`.

## 10. Conferência final

```
curl -sI https://helpdesk.suaempresa.com.br | grep -i -E "strict-transport|x-frame|x-content|x-powered|server"
for caminho in /.env /storage/logs/laravel.log /register /; do
  printf "%s -> " "$caminho"; curl -s -o /dev/null -w "%{http_code}\n" "https://helpdesk.suaempresa.com.br$caminho"
done
php artisan config:show app.debug       # deve mostrar false
php artisan test --filter SegurancaTest  # no computador de desenvolvimento
```

Esperado: `/.env` e o log com 403 ou 404, `/register` com 404, `/` com redirecionamento (302) para o login e nenhum `X-Powered-By`.

## 11. O que este pacote ainda não cobre

- **CSP** (política de conteúdo): o site usa scripts de CDN, então exige um ajuste cuidadoso.
- **2FA obrigatório** para administradores (o Jetstream já oferece; cada pessoa ativa em Perfil).
- **Auditoria**: registro de quem alterou o quê.
- **Monitoramento** e alertas (disco, erros, site fora do ar) e **antivírus** para anexos.
- Um **teste de invasão** por alguém de segurança, se o sistema ficar exposto à internet.
- Acompanhe o `storage/logs` na primeira semana e mantenha o sistema e o PHP atualizados.

## 12. Checklist de segurança antes de liberar (revisão de 17/11/2026)

No computador de desenvolvimento, **antes** de enviar para o servidor:

```
composer update laravel/framework livewire/livewire phpoffice/phpspreadsheet --with-all-dependencies
composer audit          # deve terminar sem avisos
php artisan test
```

- `laravel/framework` precisa estar em **13.40 ou mais novo** (correções de segurança de jun/set/out/nov de 2026).
- `livewire/livewire` precisa estar em **3.8.3 ou mais novo** (correção de XSS de set/2026).

No servidor:

- **PHP 8.3.36 ou mais novo** (`php -v`). Versões anteriores têm falhas críticas de execução remota (CVE-2026-109618/109619).
- `.env`:
  - `APP_ENV=production`, `APP_DEBUG=false`
  - `APP_URL=https://helpdesk.suaempresa.com.br` (exatamente o endereço usado: o sistema recusa outros endereços)
  - `ADMIN_2FA_REQUIRED=true` (administradores precisam ativar a verificação em duas etapas)
  - `SESSION_SECURE_COOKIE=true`, `SESSION_ENCRYPT=true`, `SESSION_DOMAIN` **vazio**
  - `REGISTRATION_ENABLED=false` (contas criadas pelo administrador)
- `chmod 640 .env` e dono `usuario:www-data`.
- Nginx com o `docs/nginx.conf.example` (só o `index.php` executa; `.env`, logs e bancos bloqueados).
- Firewall: só 22 (SSH por chave), 80 e 443 abertos. Banco ouvindo só em `127.0.0.1`.
- Backups diários (`scripts/backup.sh`) copiados para fora do servidor.
- Rode a seção 10 (conferência final) depois de publicar.

### DNS (no provedor do domínio)
- Criar **apenas** um registro `A` com nome `portal` apontando para o IP do servidor (TTL 300 no início).
- Não alterar os registros existentes (`@`, `www`, `MX`, `TXT`) nem os servidores DNS do domínio.
- Se o Certbot reclamar de CAA, acrescentar `CAA 0 issue "letsencrypt.org"`.
