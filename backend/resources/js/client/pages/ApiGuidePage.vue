<script setup>
import { ref, computed } from 'vue';
import { RouterLink } from 'vue-router';
import CopyButton from '@/components/CopyButton.vue';
import { clientAuth } from '../lib/clientAuth';
import { t } from '../lib/i18n';

const me = computed(() => clientAuth.me ?? {});
const endpoint = computed(() => `${me.value.fetch_url || 'https://your-gateway'}/v1/fetch`);
const user = computed(() => me.value.account?.username || 'YOUR_USERNAME');

const gateway = computed(() => me.value.gateway ?? {});
const proxyHost = computed(() => gateway.value.host || 'your-gateway');
const httpPort = computed(() => gateway.value.http_port || 8443);
const httpProxy = computed(() => `${proxyHost.value}:${httpPort.value}`);

const langs = ['cURL', 'Python', 'Node.js', 'PHP'];

// ── Standard proxy (HTTP/HTTPS CONNECT) ──────────────────────────────────────
const plang = ref('cURL');
const proxySnippets = computed(() => {
    const u = user.value;
    const h = httpProxy.value;
    return {
        cURL: `# HTTP / HTTPS (the proxy tunnels TLS with CONNECT)
curl -x 'http://${u}:YOUR_PASSWORD@${h}' https://httpbin.org/ip`,

        Python: `import requests

# HTTP / HTTPS (CONNECT) — the same proxy handles both
proxies = {
    "http":  "http://${u}:YOUR_PASSWORD@${h}",
    "https": "http://${u}:YOUR_PASSWORD@${h}",
}
r = requests.get("https://httpbin.org/ip", proxies=proxies, timeout=30)
print(r.status_code, r.text)`,

        'Node.js': `// HTTP / HTTPS (CONNECT) — npm i undici
import { ProxyAgent, request } from "undici";

const agent = new ProxyAgent("http://${u}:YOUR_PASSWORD@${h}");
const { statusCode, body } = await request("https://httpbin.org/ip", { dispatcher: agent });
console.log(statusCode, await body.text());`,

        PHP: `<?php
// HTTP / HTTPS (CONNECT)
$ch = curl_init("https://httpbin.org/ip");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_PROXY        => "${h}",
    CURLOPT_PROXYUSERPWD => "${u}:YOUR_PASSWORD",
]);
echo curl_exec($ch); curl_close($ch);`,
    };
});

// ── Request API (POST /v1/fetch) ─────────────────────────────────────────────
const lang = ref('cURL');
const snippets = computed(() => {
    const ep = endpoint.value;
    const u = user.value;
    return {
        cURL: `# GET through a residential exit
curl -s -u "${u}:YOUR_PASSWORD" ${ep} \\
  -H 'Content-Type: application/json' \\
  -d '{"method":"GET","url":"https://httpbin.org/ip"}'

# POST with headers and a body
curl -s -u "${u}:YOUR_PASSWORD" ${ep} \\
  -H 'Content-Type: application/json' \\
  -d '{"method":"POST","url":"https://httpbin.org/post",
       "headers":{"Content-Type":"application/json"},
       "body":"{\\"hello\\":\\"world\\"}"}'

# The response "body" field is base64 — decode it:
#   ... | jq -r .body | base64 -d`,

        Python: `import base64, requests

ENDPOINT = "${ep}"
AUTH = ("${u}", "YOUR_PASSWORD")

# GET
r = requests.post(ENDPOINT, auth=AUTH, json={
    "method": "GET",
    "url": "https://httpbin.org/ip",
})
res = r.json()
body = base64.b64decode(res["body"]).decode("utf-8", "replace")
print(res["status"], body)

# POST with a JSON payload and custom headers
r = requests.post(ENDPOINT, auth=AUTH, json={
    "method": "POST",
    "url": "https://httpbin.org/post",
    "headers": {"Content-Type": "application/json", "User-Agent": "my-scraper/1.0"},
    "body": '{"hello": "world"}',
})`,

        'Node.js': `// Node 18+ (global fetch)
const ENDPOINT = "${ep}";
const auth = "Basic " + Buffer.from("${u}:YOUR_PASSWORD").toString("base64");

async function fetchViaProxy(payload) {
  const res = await fetch(ENDPOINT, {
    method: "POST",
    headers: { Authorization: auth, "Content-Type": "application/json" },
    body: JSON.stringify(payload),
  });
  const data = await res.json();
  const body = Buffer.from(data.body, "base64").toString("utf8");
  return { status: data.status, headers: data.headers, body };
}

// GET
console.log(await fetchViaProxy({ method: "GET", url: "https://httpbin.org/ip" }));

// POST
await fetchViaProxy({
  method: "POST",
  url: "https://httpbin.org/post",
  headers: { "Content-Type": "application/json" },
  body: JSON.stringify({ hello: "world" }),
});`,

        PHP: `<?php
$endpoint = "${ep}";

function fetch_via_proxy(array $payload): array {
    global $endpoint;
    $ch = curl_init($endpoint);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_USERPWD        => "${u}:YOUR_PASSWORD",
        CURLOPT_HTTPHEADER     => ["Content-Type: application/json"],
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => json_encode($payload),
    ]);
    $data = json_decode(curl_exec($ch), true);
    curl_close($ch);
    $data["body"] = base64_decode($data["body"]);
    return $data;
}

// GET
$res = fetch_via_proxy(["method" => "GET", "url" => "https://httpbin.org/ip"]);
echo $res["status"] . "\\n" . $res["body"];

// POST
fetch_via_proxy([
    "method"  => "POST",
    "url"     => "https://httpbin.org/post",
    "headers" => ["Content-Type" => "application/json"],
    "body"    => json_encode(["hello" => "world"]),
]);`,
    };
});
</script>

<template>
    <div class="space-y-6">
        <div>
            <h1 class="text-xl font-semibold text-slate-900">{{ t('API guide') }}</h1>
            <p class="text-sm text-slate-500">{{ t('Two ways to use your account: a standard HTTP/HTTPS proxy, or the request API. Same username and password for both.') }}</p>
        </div>

        <!-- Standard proxy: HTTP/HTTPS (CONNECT) -->
        <div class="card p-5">
            <h2 class="term-title mb-3"><span>▸</span> {{ t('HTTP / HTTPS proxy') }}</h2>
            <p class="mb-3 text-sm text-slate-500">{{ t('Point any HTTP client at the gateway — no code changes, just a proxy setting.') }}</p>
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="label">{{ t('HTTP / HTTPS (CONNECT)') }}</dt>
                    <dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900">{{ httpProxy }} <CopyButton :text="httpProxy" /></dd>
                </div>
                <div>
                    <dt class="label">{{ t('Username') }}</dt>
                    <dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900">{{ user }} <CopyButton :text="user" /></dd>
                </div>
            </dl>

            <div class="mt-4 overflow-hidden rounded-md border border-line">
                <div class="flex items-center gap-1 border-b border-line px-3 py-2">
                    <button
                        v-for="l in langs" :key="l" type="button"
                        class="rounded-md px-3 py-1.5 text-sm"
                        :class="plang === l ? 'bg-elevated text-accent' : 'text-slate-500 hover:text-slate-800'"
                        @click="plang = l"
                    >{{ l }}</button>
                    <div class="ml-auto"><CopyButton :text="proxySnippets[plang]" :label="t('Copy')" /></div>
                </div>
                <pre class="overflow-x-auto px-4 py-4 text-xs leading-relaxed text-slate-800"><code>{{ proxySnippets[plang] }}</code></pre>
            </div>
            <p class="mt-2 text-xs text-slate-500">{{ t('Works with any HTTP client. Your password is shown only once, on the') }} <RouterLink :to="{ name: 'dashboard' }" class="text-accent">{{ t('Dashboard') }}</RouterLink>.</p>
        </div>

        <!-- Request API -->
        <div class="card p-5">
            <h2 class="term-title mb-2"><span>▸</span> {{ t('Request API (POST /v1/fetch)') }}</h2>
            <p class="mb-3 text-sm text-slate-500">{{ t('No proxy setting needed: POST a request description to one HTTPS endpoint and get the response as JSON. Handy behind a CDN.') }}</p>
            <dl class="grid gap-3 text-sm sm:grid-cols-2">
                <div>
                    <dt class="label">{{ t('Endpoint') }}</dt>
                    <dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900">{{ endpoint }} <CopyButton :text="endpoint" /></dd>
                </div>
                <div>
                    <dt class="label">{{ t('Username') }}</dt>
                    <dd class="num flex items-center justify-between gap-2 rounded border border-line-strong bg-black px-3 py-2 text-slate-900">{{ user }} <CopyButton :text="user" /></dd>
                </div>
            </dl>
            <p class="mt-3 text-xs text-slate-500">{{ t('Auth is HTTP Basic:') }} <code>username:password</code>.</p>
        </div>

        <!-- Request / response reference -->
        <div class="grid gap-4 md:grid-cols-2">
            <div class="card p-5 text-sm">
                <h3 class="mb-2 font-semibold text-slate-900">{{ t('Request body (JSON)') }}</h3>
                <ul class="space-y-1 text-slate-600">
                    <li><code class="text-accent">method</code> — GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS</li>
                    <li><code class="text-accent">url</code> — {{ t('absolute http(s) URL') }}</li>
                    <li><code class="text-accent">headers</code> — {{ t('object of request headers (optional)') }}</li>
                    <li><code class="text-accent">body</code> — {{ t('string payload (optional)') }}</li>
                    <li><code class="text-accent">body_base64</code> — {{ t('true if the body is base64 (binary)') }}</li>
                </ul>
            </div>
            <div class="card p-5 text-sm">
                <h3 class="mb-2 font-semibold text-slate-900">{{ t('Response (JSON)') }}</h3>
                <ul class="space-y-1 text-slate-600">
                    <li><code class="text-accent">status</code> — {{ t('upstream HTTP status') }}</li>
                    <li><code class="text-accent">headers</code> — {{ t('response headers (object of arrays)') }}</li>
                    <li><code class="text-accent">body</code> — {{ t('base64-encoded response body') }}</li>
                    <li><code class="text-accent">truncated</code> — {{ t('true if the body hit the 16 MiB cap') }}</li>
                </ul>
            </div>
        </div>

        <!-- Request API code examples -->
        <div class="card">
            <div class="flex items-center gap-1 border-b border-line px-3 py-2">
                <button
                    v-for="l in langs" :key="l" type="button"
                    class="rounded-md px-3 py-1.5 text-sm"
                    :class="lang === l ? 'bg-elevated text-accent' : 'text-slate-500 hover:text-slate-800'"
                    @click="lang = l"
                >{{ l }}</button>
                <div class="ml-auto"><CopyButton :text="snippets[lang]" :label="t('Copy')" /></div>
            </div>
            <pre class="overflow-x-auto px-4 py-4 text-xs leading-relaxed text-slate-800"><code>{{ snippets[lang] }}</code></pre>
        </div>

        <p class="text-xs text-slate-500">{{ t('Private/LAN destinations and mail ports are blocked. Keep requests within the') }} <RouterLink :to="{ name: 'terms' }" class="text-accent">{{ t('Acceptable Use Policy') }}</RouterLink>.</p>
    </div>
</template>
