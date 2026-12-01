### The backup key of this server

The key that seals the secret values of every backup and template this server
writes: **32 random bytes in base64**, 44 characters ending in `=`.

To make a new one:

```
openssl rand -base64 32
```

To let this server restore what another server wrote to the same backup
store, paste the key that server uses instead.

**Keep a copy of the key somewhere safe before you paste it.** It is stored
**encrypted** on this server and never shown back to anyone — including the
assistant that sent you here. A backup sealed with a key that nobody holds any
more cannot be restored.
