# VM images

A VM image is a disk with the engine already installed and the panel image already downloaded. You build it once per release and start as many servers from it as you like. Each server sets itself up on its first boot, in about two minutes, with its own passwords, keys, certificate and address. No two servers share a secret.

This page is for whoever starts servers in bulk: a hosting provider, a Proxmox cluster, or a cloud marketplace listing. If you have one VPS and want the engine on it, use the [one-line install](install.md) instead.

The flow has three steps:

1. **Build** the image once: `--prepare-image`, then `--seal`, then take a snapshot or template.
2. **Start** a server from it. Your cloud-init user-data can name the panel's URL and the setup wizard's token, and a URL to call when the server is ready.
3. **Hand over** the setup link. The server writes it to `/root/panelalpha-setup.txt`, and it can also POST it to your URL. The customer opens the link and creates the first admin.

## 1. Build the image

Start from a fresh VM: Debian 13, or Ubuntu 24.04 or later. Give it at least 25 GB of disk and 4 GB of RAM, with internet access. Then run the two steps in order:

```bash
curl --proto '=https' -fsSL https://get.panelalpha.com/engine | sh -s -- --prepare-image --edition single-server-community
bash /opt/panelalpha/shared-hosting/scripts/installer.sh --seal
```

- **`--prepare-image`** installs the engine with temporary passwords and downloads every image the engine uses. It also puts the edition's panel image into the engine's local registry. Then it stops the engine and installs the first-boot services. It deploys nothing and asks for no certificate.
  - Add `--php-webserver nginx`, `--image-tag` or `--engine-version` here to choose them for every server.
  - Add `--update-on-first-boot` and every server updates its engine to the newest release right after its first boot, so an image built a few releases ago still starts servers on the current engine. A server's `PANELALPHA_UPDATE_ENGINE` overrides it.
- **`--seal`** is the last step before the snapshot.
  - It installs pending updates. It refuses to finish while a security update is still pending or the firewall is off.
  - It then removes everything unique to this VM: the engine's passwords, databases, certificates and logs, the SSH host keys, every `authorized_keys`, all passwords, the machine-id, cloud-init's state, and the history.
  - Last, it fills the free space with zeros, so the image compresses well. On a thin disk you don't plan to compress, `bash /opt/panelalpha/shared-hosting/scripts/seal-image.sh --no-zero-fill` skips this.

**Do not log in again after the seal.** Shut the VM down and take the snapshot or template. From the seal on, `root` SSH logins print "still setting up" and close, until a server's first boot ends.

An image builder such as Packer runs exactly these two steps, in a VM it starts on the target platform: a Proxmox/KVM qcow2, a DigitalOcean or Vultr snapshot, an AWS AMI.

Build a new image for each engine release. A server started from an older image can be [updated](updating.md) like any other.

## 2. What you can pass to a new server

A server reads `/etc/panelalpha/first-boot.env` on its first boot. Your cloud-init user-data writes it with `write_files`. Every key is optional; with no file at all, the server takes its own address and makes its own token.

| Key | What it does |
|---|---|
| `PANELALPHA_PANEL_URL` | The panel's URL, for example `https://panel.customer.com`. The setup wizard is then at `<URL>/setup/<token>`. Point the name's DNS at the server's address first, or the panel gets a self-signed certificate until it does. |
| `PANELALPHA_SETUP_TOKEN` | The setup wizard's token: 16 to 128 characters of `A-Z a-z 0-9 _ -`. Choose it yourself, and you know the setup link before the server has even booted. Anything else is ignored, and the server makes its own. |
| `PANELALPHA_NOTIFY_URL` | An `https://` URL that receives a POST with the result when the first boot ends (below). |
| `PANELALPHA_NOTIFY_SECRET` | Signs that POST with `X-PanelAlpha-Signature: sha256=<HMAC-SHA256 of the body>`. |
| `PANELALPHA_DOMAIN` | The name the engine's API is handed out under, instead of its IP address. |
| `PANELALPHA_HUB_CODE` | Connects the panel to PanelAlpha Connect instead of showing a setup wizard. |
| `PANELALPHA_LICENSE_KEY` | The licence key of a paid edition. |
| `PANELALPHA_EMAIL` | Contact and Let's Encrypt email. |
| `PANELALPHA_UPDATE_ENGINE` | `1`: update the engine to its newest release once the first boot has set it up. `0`: do not. Without it, the server does what the image was built with (`--update-on-first-boot`). |

The file is read line by line as `KEY=VALUE`, never run, so `export` and quotes are fine. It is deleted once the first boot has worked. It stays after a failure, so the next try uses the same choices.

**Use `#cloud-config` with `write_files`, not a shell script.** cloud-init writes files before the first boot starts. A user-data shell script runs too late: the first boot has already begun without your choices.

### Examples

Ready user-data files are in [`cloud-init/`](cloud-init/). Each is a complete `#cloud-config`; replace its `<UPPERCASE>` placeholders.

| File | For |
|---|---|
| [`minimal.yaml`](cloud-init/minimal.yaml) | An SSH key only. The server takes its own address and token; read the link from `/root/panelalpha-setup.txt`. |
| [`own-domain.yaml`](cloud-init/own-domain.yaml) | The panel and the engine's API on names of your own, with Let's Encrypt. |
| [`provisioning.yaml`](cloud-init/provisioning.yaml) | A billing or provisioning system: its own setup token, and a signed POST when the server is ready. |
| [`connect.yaml`](cloud-init/connect.yaml) | Connecting to PanelAlpha Connect instead of a setup wizard. |
| [`paid-edition.yaml`](cloud-init/paid-edition.yaml) | A paid edition's licence key. |
| [`update-engine.yaml`](cloud-init/update-engine.yaml) | An image older than the newest release: update the engine on first boot. |
| [`proxmox.yaml`](cloud-init/proxmox.yaml) | A Proxmox `--cicustom` snippet, with the network from `--ipconfig0`. |
| [`private-ca.yaml`](cloud-init/private-ca.yaml) | A notify endpoint whose certificate comes from your own CA. |

A placeholder left in place is ignored, not used: `<SETUP_TOKEN>` is not a valid token, so the server makes its own, and `<PANEL_HOST>` is not a host, so the panel takes the server's address.

One file per server, filled from a shell:

```bash
token=$(openssl rand -hex 24)
secret=$(openssl rand -hex 32)
sed -e "s|<SSH_PUBLIC_KEY>|$(cat ~/.ssh/id_ed25519.pub)|" \
    -e "s|<PANEL_HOST>|panel.customer1.com|" \
    -e "s|<SETUP_TOKEN>|$token|" \
    -e "s|<NOTIFY_URL>|https://billing.example.com/panelalpha/ready?server=1234|" \
    -e "s|<NOTIFY_SECRET>|$secret|" \
    provisioning.yaml > customer1.yaml
echo "Setup link: https://panel.customer1.com/setup/$token"
```

Check a filled file before you use it, on any machine with cloud-init: `cloud-init schema --config-file customer1.yaml`.

A filled `provisioning.yaml`:

```yaml
#cloud-config
disable_root: false
users:
  - name: root
    ssh_authorized_keys:
      - ssh-ed25519 AAAA... you@example.com
write_files:
  - path: /etc/panelalpha/first-boot.env
    permissions: "0600"
    content: |
      PANELALPHA_PANEL_URL=https://panel.customer.com
      PANELALPHA_SETUP_TOKEN=Qm4tY2xvbmUtMDAxLXNldHVwLXRva2Vu
      PANELALPHA_NOTIFY_URL=https://billing.example.com/panelalpha/ready?server=1234
      PANELALPHA_NOTIFY_SECRET=a-long-random-secret
```

### Updating the engine on first boot

With `PANELALPHA_UPDATE_ENGINE=1`, or an image built with `--update-on-first-boot`, the first boot sets the server up from the image, then runs the engine's own updater: the same one the panel's Update button and `pae system:update` start.

- The first boot waits for the update, at most an hour, so root's SSH and your notify URL come after it.
- The update needs internet access. Without it the update fails, and the server keeps the engine from the image.
- An image that is already at the newest release changes nothing (`up_to_date`). A newest release older than the image is refused (`refused`).
- A failed update rolls back. The server still works on the image's engine, and the first boot still counts as done.
- `pae system:update --status` says how the update ended, and its log is under `/opt/panelalpha/log/engine-updates/latest`.

The image holds no password and no SSH key of its own. Pass a key, as above or with the provider's own SSH-key option, or nobody can log in.

### Knowing when a server is ready

- **`cloud-init status --wait` returns once the first boot has ended.** cloud-init's last stage runs after it, so any tooling that waits for cloud-init (Packer, Terraform, an Ansible play) waits for the setup too.
- **Each server has new SSH host keys.** Tooling that remembered the build VM's host key refuses the first connection; that is the seal doing its job.
- **`/var/lib/panelalpha/first-boot.status`** says `running`, `done` or `failed`, readable by any user.
- **About a minute and a half** on 4 cores and 4 GB, from the service's start to a panel answering its setup link: about half a minute to set up the engine and three quarters of a minute for the panel's deploy. Build the image again after each release and leave `--update-on-first-boot` off: the update only pays off for an image older than the newest release, and it adds the updater's own run.
- **The app recipes are downloaded in the background**, once the panel is up; until then the engine deploys with the recipes it ships. The Cloudflare address ranges come from the image, and the next update refreshes them.

### What you get back

When the first boot ends, `/root/panelalpha-setup.txt` (readable by root only, also shown at root's next login) says:

```
PanelAlpha on this server

Panel:         https://panel.customer.com
Finish setup:  https://panel.customer.com/setup/Qm4tY2xvbmUtMDAxLXNldHVwLXRva2Vu
Engine API:    https://203.0.113.7:2011/api
Open ports:    2011/tcp 21/tcp 22/tcp 2222/tcp 30000:30009/tcp 443/tcp 80/tcp

The setup link works once: creating the first admin account closes it.
```

With `PANELALPHA_NOTIFY_URL`, the same is POSTed as JSON (`Content-Type: application/json`). It is retried 5 times and kept in `/var/lib/panelalpha/first-boot.json`:

```json
{
  "status": "ready",
  "ip": "203.0.113.7",
  "engine_url": "https://203.0.113.7:2011",
  "api_url": "https://203.0.113.7:2011/api",
  "panel_url": "https://panel.customer.com",
  "setup_url": "https://panel.customer.com/setup/Qm4tY2xvbmUtMDAxLXNldHVwLXRva2Vu",
  "engine_version": "2.5.4"
}
```

- **`status`** is one of three values:
  - `ready`: everything worked.
  - `panel_failed`: the engine is up but the panel did not deploy. `error` says why.
  - `failed`: the first boot itself failed. `exit_code` and `log` say where to look.
- **`engine_update`** is there only when an update was asked for. It holds the updater's `result` (`updated`, `up_to_date`, `refused`, `failed`, or `running` if it took over an hour), `from_version`, `to_version` and `exit_code`. After `updated`, `engine_version` is the new version.
- **The body carries the setup link**, which is a secret until the first admin exists. Check the signature before you trust it, for example in PHP:

```php
$expected = 'sha256=' . hash_hmac('sha256', file_get_contents('php://input'), $secret);
hash_equals($expected, $_SERVER['HTTP_X_PANELALPHA_SIGNATURE'] ?? '') or exit(http_response_code(403));
```

The server must trust your URL's certificate. A public CA works; for a private CA, add it with cloud-init's `ca_certs`.

## Providers

The server needs these ports open to customers: 22, 80, 443, 2011 (engine API), 21 and 30000-30009 (FTP), and 2222 (SFTP). The engine's own firewall opens them on the server. On a cloud with its own firewall or security group, open them there too.

### Proxmox VE

1. Build the qcow2 with the `qemu.proxmox` recipe, or run the two build steps by hand in a VM. Then make it a template:

   ```bash
   qm create 9000 --name panelalpha-2.5.4 --memory 4096 --cores 2 --net0 virtio,bridge=vmbr0 \
     --scsihw virtio-scsi-single --serial0 socket --vga serial0 --agent 1
   qm importdisk 9000 panelalpha-engine.qcow2 local-lvm
   qm set 9000 --scsi0 local-lvm:vm-9000-disk-0 --boot order=scsi0 --ide2 local-lvm:cloudinit
   qm template 9000
   ```

2. Write each server's user-data, as above, into a snippets storage. Enable `snippets` on that storage first, for example `local`: `/var/lib/vz/snippets/`.

3. Start a server:

   ```bash
   qm clone 9000 101 --full --name panel-customer1
   qm set 101 --ipconfig0 ip=203.0.113.7/24,gw=203.0.113.1 --nameserver 1.1.1.1 \
     --cicustom "user=local:snippets/panel-customer1.yaml"
   qm resize 101 scsi0 40G
   qm start 101
   ```

With `--cicustom user=`, Proxmox does not add its own `--sshkeys` and `--ciuser` to the user-data, so put the SSH key in the snippet itself. The network still comes from `--ipconfig0`.

To know the panel's address before the server boots, give it a static IP like this. Then `PANELALPHA_PANEL_URL` can be a name you already pointed at that IP.

### AWS EC2

Build the AMI with the `amazon-ebs.marketplace` recipe. It requires IMDSv2. The server finds its public address from the metadata service, because the instance's interface only carries the private one.

```bash
aws ec2 run-instances --image-id ami-0123456789abcdef0 --instance-type t3.large \
  --key-name my-key --security-group-ids sg-0123 --subnet-id subnet-0123 \
  --metadata-options HttpTokens=required,HttpEndpoint=enabled \
  --block-device-mappings 'DeviceName=/dev/xvda,Ebs={VolumeSize=40,VolumeType=gp3}' \
  --user-data file://user-data.yaml
```

Without an Elastic IP, the public address changes on every stop and start; the server follows it (below). Give the server an Elastic IP before its first boot if `PANELALPHA_PANEL_URL` names a host you set up in DNS.

### DigitalOcean

Build the snapshot with the `digitalocean.marketplace` recipe. It also passes DigitalOcean's own `99-img-check.sh`.

```bash
doctl compute droplet create panel-customer1 --image <snapshot-id> --size s-2vcpu-4gb --region fra1 \
  --ssh-keys <key-fingerprint> --user-data-file user-data.yaml --wait
```

The public address comes from DigitalOcean's metadata service. A Reserved IP can be attached at any time, but the engine keeps the Droplet's own address.

### Vultr

Build the snapshot with the `vultr.marketplace` recipe. It installs Vultr's own cloud-init package.

```bash
vultr-cli instance create --region fra --plan vc2-2c-4gb --snapshot <snapshot-id> \
  --ssh-keys <key-id> --userdata "$(cat user-data.yaml)"
```

**As a Vultr Marketplace app**, define an App Variable `setup_token`. Vultr generates it for each deploy and shows it on the instance's *App Instructions* page. The server uses it when `first-boot.env` names no token, so the link Vultr shows works.

### Hetzner Cloud and any other cloud-init host

Any provider that passes cloud-init user-data works the same way. Hetzner, for example:

```bash
hcloud server create --name panel-customer1 --image <snapshot-id> --type cx32 --location fsn1 \
  --ssh-key my-key --user-data-from-file user-data.yaml
```

On a host that is not AWS, DigitalOcean or Vultr, the public address is the default route's source, which is the public one on Hetzner and on most VPS. A server behind NAT, whose interface carries only a private address, takes that private address; move it afterwards with `move-address.sh --ipv4` (below).

## When something goes wrong

| What you see | Where to look |
|---|---|
| An SSH login says the server is still being set up | `systemctl status panelalpha-first-boot`. Log in again when it ends. |
| The login screen says the setup failed | `/var/log/panelalpha/first-boot.log`, readable by root only |
| `"status": "panel_failed"` | the setup file names the command that tries the panel again |
| The notify URL got nothing | `journalctl -u panelalpha-first-boot` says whether it was reached; `/var/lib/panelalpha/first-boot.json` holds what it would have got |
| The setup link is lost | `php artisan panel:setup-url` in the panel's container makes a new one |

To run the first boot again after fixing the cause, run `bash /opt/panelalpha/shared-hosting/scripts/image-first-boot.sh` as root. It uses the same `first-boot.env`, and does nothing once a first boot has finished.

## When the address changes

On every boot after the first, `panelalpha-address.service` compares the server's public address with the one the engine has. When they differ, it:

- moves `default_ipv4`, the engine's URL and its IP certificate to the new address
- renders the webserver and mail configuration again
- redeploys the panel on the new address, if it was served on the old one

A name you gave the engine or the panel stays. Point its DNS at the new address yourself. Projects reached by a generated `*.<address>.panelalpha.direct` name do not move, because those names are tied to the old address. To move by hand, run `bash /opt/panelalpha/shared-hosting/scripts/move-address.sh --ipv4 <address>`.

## Limits

- **The panel version is the one built in.** A server deploys the panel image the image was built with. Update it afterwards as on any engine.
- **The panel must accept setup tokens.** It needs a panel release that reads `PANELALPHA_SETUP_TOKEN`. An older panel image deploys, but nobody can finish its setup.
- **One server per first boot.** Cloning a server that has already booted copies its secrets. Always clone the sealed image or template.
