// Brazilian-Portuguese copy for the client portal. Keyed by the exact English
// source string used in the templates; absent keys fall back to English.
// Written as native pt-BR marketing/product copy — not a literal translation.
export const PT = {
    // ── Shared / nav ──────────────────────────────────────────────
    'Sign in': 'Entrar',
    'Sign out': 'Sair',
    'Dashboard': 'Painel',
    'Traffic': 'Tráfego',
    'Sessions': 'Sessões',
    'API guide': 'Guia da API',
    'Buy data': 'Comprar dados',
    'Buy more': 'Comprar mais',
    'Copy': 'Copiar',
    'Status': 'Status',
    'Username': 'Usuário',
    'Password': 'Senha',
    'Endpoint': 'Endpoint',
    'Total': 'Total',
    'Allowance': 'Franquia',
    'Back': 'Voltar',
    'Terms': 'Termos',
    'Privacy': 'Privacidade',
    'Acceptable Use Policy': 'Política de Uso Aceitável',
    'Create an account': 'Criar conta',

    // ── Landing: nav + hero ───────────────────────────────────────
    'Flow': 'Fluxo',
    'Pricing': 'Preços',
    'Take a key': 'Pegue sua chave',
    'Residential proxy API — Brazil': 'API de proxy residencial — Brasil',
    'Residential exits.': 'Saída residencial.',
    'Raw request API.': 'API direta de requisições.',
    'Your traffic is your business.': 'Seu tráfego é só seu.',
    "Real home lines, one HTTPS endpoint. We move your requests through the pool — we don't read them, keep their contents, or sell them. What you scrape is on you.":
        'Linhas residenciais de verdade, um único endpoint HTTPS. A gente encaminha suas requisições pelo pool — sem ler, sem guardar o conteúdo, sem vender nada. O que você coleta é com você.',
    'See the flow': 'Ver o fluxo',
    'BTC · by the gigabyte · no name, no email': 'BTC · por gigabyte · sem nome, sem e-mail',

    // ── Landing: stats ────────────────────────────────────────────
    'IP risk score': 'Risco do IP',
    'Low': 'Baixo',
    'Exit type': 'Tipo de saída',
    'Residential': 'Residencial',
    'Region': 'Região',
    'Brazil': 'Brasil',
    'Access': 'Acesso',
    'Key only': 'Só com chave',

    // ── Landing: flow ─────────────────────────────────────────────
    'How traffic moves': 'Como o tráfego circula',
    'One request goes in from your code and comes back out through a residential line. The target only ever sees the exit — your origin never touches it.':
        'Sua aplicação manda uma requisição; ela sai por uma linha residencial e a resposta volta. O site de destino só enxerga a saída — sua origem nunca aparece.',
    'In': 'Entra',
    'Your code POSTs a JSON request to': 'Sua aplicação faz um POST com uma requisição JSON para',
    'over HTTPS.': 'via HTTPS.',
    'Through': 'Passa',
    'The gateway tunnels it to a home node; the call leaves from that residential IP.':
        'O gateway leva por um túnel até um nó residencial; a chamada sai por aquele IP residencial.',
    'Out': 'Sai',
    'Status, headers and body come straight back as JSON. Only bytes are counted.':
        'Status, cabeçalhos e corpo voltam direto em JSON. Só os bytes são contabilizados.',
    'your origin IP': 'seu IP de origem',
    '203.0.113.* (hidden)': '203.0.113.* (oculto)',
    'target sees': 'o destino vê',
    '45.167.x.x — residential, BR': '45.167.x.x — residencial, BR',

    // ── Landing: how it works ─────────────────────────────────────
    'Register in one step. You get a random key — no name, no email. That key is the account.':
        'Cadastro em um passo. Você recebe uma chave aleatória — sem nome, sem e-mail. Essa chave é a conta.',
    'Point a request': 'Aponte uma requisição',
    'POST method, URL, headers and body to one endpoint. HTTP Basic with your key.':
        'Faça um POST com método, URL, cabeçalhos e corpo para um único endpoint. HTTP Basic com a sua chave.',
    'It exits residential': 'Sai como residencial',
    'The call leaves through a real home line in the pool. The target sees that IP, never yours.':
        'A chamada sai por uma linha residencial de verdade do pool. O destino vê esse IP, nunca o seu.',

    // ── Landing: features ─────────────────────────────────────────
    "We don't read your traffic": 'Não lemos o seu tráfego',
    'Request and response bodies pass through and are not stored. We never inspect or sell what you send.':
        'Os corpos de requisição e resposta só passam — não guardamos nada. Nunca inspecionamos nem vendemos o que você envia.',
    'Every method, your headers': 'Todos os métodos, seus cabeçalhos',
    'GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS. Full header and body control, JSON in and out.':
        'GET, POST, PUT, PATCH, DELETE, HEAD, OPTIONS. Controle total de cabeçalhos e corpo, JSON na entrada e na saída.',
    'Residential, not datacenter': 'Residencial, não datacenter',
    'Exits are real home connections in the pool — the IPs sites trust, with a low block rate.':
        'As saídas são conexões residenciais de verdade do pool — os IPs em que os sites confiam, com baixa taxa de bloqueio.',
    'Metered by the byte': 'Medido por byte',
    'Pay per gigabyte in BTC. Allowance is data, not time. It stops when it runs out — nothing silent.':
        'Pague por gigabyte em BTC. A franquia é de dados, não de tempo. Acabou, parou — sem surpresa.',
    'One hardened endpoint': 'Um endpoint único e protegido',
    'A single HTTPS surface you can sit behind a CDN. No open proxy ports to scan.':
        'Uma única superfície HTTPS que você pode colocar atrás de um CDN. Sem portas de proxy abertas para escanear.',
    'Fixed or rotating': 'Fixo ou rotativo',
    'Pin a single exit IP, or spread every request across the whole pool. Your call, per account.':
        'Fixe um único IP de saída ou distribua cada requisição por todo o pool. Você decide, por conta.',

    // ── Landing: API + pricing + footer ───────────────────────────
    'One endpoint, any request': 'Um endpoint, qualquer requisição',
    'POST the request you want made — method, URL, headers, body. It runs through the pool and hands back status, headers and body. Just HTTPS and JSON; works from anything.':
        'Faça um POST com a requisição que você quer — método, URL, cabeçalhos, corpo. Ela roda pelo pool e devolve status, cabeçalhos e corpo. Só HTTPS e JSON; funciona de qualquer lugar.',
    'By the gigabyte, in BTC. No subscription, no expiry — only data counts. Buy when you need it.':
        'Por gigabyte, em BTC. Sem assinatura, sem validade — só os dados contam. Compre quando precisar.',
    'Lawful data collection only. DDoS, scanning, intrusion, malware and other abuse are out of bounds and enforced to protect the people whose lines carry the traffic — see the':
        'Apenas coleta de dados lícita. DDoS, varredura, invasão, malware e outros abusos são proibidos e combatidos para proteger as pessoas cujas linhas carregam o tráfego — veja a',

    // ── Login ─────────────────────────────────────────────────────
    'Paste the access key you saved when you created your account.':
        'Cole a chave de acesso que você salvou quando criou a conta.',
    'Access key': 'Chave de acesso',
    'That access key is not valid.': 'Essa chave de acesso não é válida.',
    'No key yet?': 'Ainda não tem uma chave?',
    "Lost your key? It can't be recovered — you'll need a new account.":
        'Perdeu a sua chave? Ela não pode ser recuperada — você vai precisar de uma conta nova.',

    // ── Landing (minimal) ─────────────────────────────────────────
    'Private Premium Residential Proxy': 'Proxy residencial premium privado',
    'Your traffic leaves from real residential homes across Brazil. A key is all you need — no email, no name.':
        'Seu tráfego sai de casas residenciais de verdade espalhadas pelo Brasil. Basta uma chave — sem e-mail, sem nome.',

    // ── Register ──────────────────────────────────────────────────
    'New account': 'Nova conta',
    'No name, no email, no payment. We generate one access key — that key is the whole account. Save it: it is shown once and cannot be recovered.':
        'Sem nome, sem e-mail, sem pagamento. A gente gera uma chave de acesso, e essa chave é a conta inteira. Guarde bem: ela aparece uma única vez e não dá para recuperar.',
    '— preference, buy later': '— preferência, compre depois',
    'Exit mode': 'Modo de saída',
    'Rotating': 'Rotativa',
    'Spread across the whole residential pool.': 'Distribui por todo o pool residencial.',
    'Fixed IP': 'IP fixo',
    'Pin traffic to a single exit.': 'Fixa o tráfego em uma única saída.',
    'Creating the account is free and charges nothing. You buy data later, by the gigabyte — roughly {price} BTC for {gb} GB.':
        'Criar a conta é grátis e não cobra nada. Você compra os dados depois, por gigabyte — cerca de {price} BTC para {gb} GB.',
    'I accept the': 'Aceito os',
    'and': 'e a',
    'Privacy Policy': 'Política de Privacidade',
    ', including the Acceptable Use Policy.': ', incluindo a Política de Uso Aceitável.',
    'You must accept the Terms and Acceptable Use Policy.':
        'Você precisa aceitar os Termos e a Política de Uso Aceitável.',
    'Generate access key': 'Gerar chave de acesso',
    'Already have a key?': 'Já tem uma chave?',
    'Your access key': 'Sua chave de acesso',
    'Save this key now': 'Salve esta chave agora',
    'Copy key': 'Copiar chave',
    'This key is the': 'Esta chave é a',
    'only': 'única',
    'way to sign in. We store only a hash of it, so if you lose it we cannot recover it or your account. Keep it in a password manager.':
        'forma de entrar. Guardamos apenas um hash dela, então se você perdê-la não há como recuperá-la nem a sua conta. Guarde-a em um gerenciador de senhas.',
    'I have saved my access key somewhere safe.': 'Salvei minha chave de acesso em um lugar seguro.',
    'Reference:': 'Referência:',
    'Continue to dashboard': 'Ir para o painel',

    // ── Client shell: banners ─────────────────────────────────────
    'Account pending': 'Conta pendente',
    "Your order is in. An operator allocates a proxy to your account shortly — this page shows your API key and usage as soon as it's live.":
        'Seu pedido foi registrado. Em breve um operador vai alocar um proxy para a sua conta — esta página mostra sua chave de API e o consumo assim que estiver ativo.',
    "You've used {percent}% of your allowance": 'Você já usou {percent}% da sua franquia',
    'Sessions stop when the allowance is exhausted. Top up to keep going.':
        'As sessões param quando a franquia se esgota. Recarregue para continuar.',

    // ── Proxy request flow ────────────────────────────────────────
    'Request a proxy': 'Pedir um proxy',
    'Request a new proxy': 'Pedir um novo proxy',
    'Submit request': 'Enviar pedido',
    'Choose how much data you need and how the traffic should exit. An operator approves it before the proxy goes live.':
        'Escolha quanto de dados você precisa e por onde o tráfego vai sair. Um operador aprova antes de o proxy entrar no ar.',
    'Request awaiting approval': 'Pedido aguardando aprovação',
    'An operator is reviewing your request for': 'Um operador está analisando seu pedido de',
    'Your credentials and usage appear here once it is approved.':
        'Suas credenciais e o consumo aparecem aqui assim que for aprovado.',
    'An operator is reviewing your proxy request. Your credentials and usage appear here once it is approved.':
        'Um operador está analisando seu pedido de proxy. Suas credenciais e o consumo aparecem aqui assim que for aprovado.',
    'Your proxy request was declined.': 'Seu pedido de proxy foi recusado.',
    'You can submit a new request below.': 'Você pode enviar um novo pedido abaixo.',
    'No proxy allocated yet': 'Nenhum proxy liberado ainda',
    'Request a proxy from the dashboard to get started.': 'Peça um proxy no painel para começar.',
    'Sessions stop when the allowance runs out. You can request a new proxy once it does.':
        'As sessões param quando a franquia acaba. Quando isso acontecer, você pode pedir um novo proxy.',

    // ── Dashboard ─────────────────────────────────────────────────
    'Rotating pool': 'Pool rotativo',
    'Data allowance': 'Franquia de dados',
    'Used this allowance': 'Usado nesta franquia',
    'Remaining': 'Restante',
    'API credentials': 'Credenciais da API',
    '•••••••• (hidden)': '•••••••• (oculta)',
    'not set': 'não definida',
    'Regenerate password': 'Gerar nova senha',
    'Generate password': 'Gerar senha',
    'Regenerating replaces the current password immediately.':
        'Gerar uma nova substitui a senha atual na hora.',
    'Recent sessions': 'Sessões recentes',
    'All': 'Todas',
    'No sessions yet. Send your first request from the': 'Nenhuma sessão ainda. Faça sua primeira requisição pelo',
    'API password': 'Senha da API',
    'Copy this now — it is shown only once. Use it with your username for HTTP Basic auth on the fetch API.':
        'Copie agora — ela aparece só uma vez. Use junto com o seu usuário na autenticação HTTP Basic da API.',
    'Done': 'Pronto',
    'Your proxy is being set up': 'Seu proxy está sendo configurado',
    "You're registered as": 'Você está cadastrado como',
    '. Once an operator allocates your proxy, your API key and usage appear here automatically.':
        '. Assim que um operador alocar o seu proxy, sua chave de API e o consumo aparecem aqui automaticamente.',
    'Review your order': 'Ver seu pedido',

    // ── Sessions ──────────────────────────────────────────────────
    'Your most recent proxy sessions and what they carried.':
        'Suas sessões de proxy mais recentes e o que passou por elas.',
    'Refresh': 'Atualizar',
    'Destination': 'Destino',
    'Exit IP': 'IP de saída',
    'Protocol': 'Protocolo',
    'Duration': 'Duração',
    'Started': 'Iniciada',
    'No sessions yet.': 'Nenhuma sessão ainda.',
    'Previous': 'Anterior',
    'Next': 'Próxima',
    'Showing {from}–{to} of {total}': 'Mostrando {from}–{to} de {total}',
    'Page {page} of {pages}': 'Página {page} de {pages}',

    // ── Usage / chart ─────────────────────────────────────────────
    'Daily download and upload across your account.': 'Download e upload diários da sua conta.',
    'Allowance used': 'Franquia usada',
    'Daily traffic': 'Tráfego diário',

    // ── API guide ─────────────────────────────────────────────────
    'Two ways to use your account: a standard HTTP/HTTPS proxy, or the request API. Same username and password for both.':
        'Duas formas de usar a sua conta: como proxy HTTP/HTTPS comum ou pela API de requisições. O usuário e a senha são os mesmos nas duas.',
    'HTTP / HTTPS proxy': 'Proxy HTTP/HTTPS',
    'Point any HTTP client at the gateway — no code changes, just a proxy setting.':
        'Aponte qualquer cliente HTTP para o gateway — sem mexer no código, só configurando o proxy.',
    'HTTP / HTTPS (CONNECT)': 'HTTP / HTTPS (CONNECT)',
    'Works with any HTTP client. Your password is shown only once, on the':
        'Funciona com qualquer cliente HTTP. A sua senha aparece só uma vez, no',
    'Request API (POST /v1/fetch)': 'API de requisições (POST /v1/fetch)',
    'No proxy setting needed: POST a request description to one HTTPS endpoint and get the response as JSON. Handy behind a CDN.':
        'Sem configurar proxy: faça um POST descrevendo a requisição para um único endpoint HTTPS e receba a resposta em JSON. Prático atrás de um CDN.',
    'Auth is HTTP Basic:': 'A autenticação é HTTP Basic:',
    'Request body (JSON)': 'Corpo da requisição (JSON)',
    'absolute http(s) URL': 'URL http(s) absoluta',
    'object of request headers (optional)': 'objeto com os cabeçalhos da requisição (opcional)',
    'string payload (optional)': 'corpo em string (opcional)',
    'true if the body is base64 (binary)': 'true se o corpo está em base64 (binário)',
    'Response (JSON)': 'Resposta (JSON)',
    'upstream HTTP status': 'status HTTP do destino',
    'response headers (object of arrays)': 'cabeçalhos da resposta (objeto de arrays)',
    'base64-encoded response body': 'corpo da resposta codificado em base64',
    'true if the body hit the 16 MiB cap': 'true se o corpo atingiu o limite de 16 MiB',
    'Private/LAN destinations and mail ports are blocked. Keep requests within the':
        'Destinos privados/LAN e portas de e-mail são bloqueados. Mantenha as requisições dentro da',

    // ── Buy ───────────────────────────────────────────────────────
    'Pick an allowance, pay in BTC. An operator confirms the payment and tops up your account.':
        'Escolha uma franquia e pague em BTC. Um operador confirma o pagamento e recarrega a sua conta.',
    'Create order': 'Criar pedido',
    'Payment': 'Pagamento',
    'Placeholder — not scannable': 'Exemplo — não escaneável',
    'Amount': 'Valor',
    'BTC address': 'Endereço BTC',
    "Payments aren't live yet — this address is a placeholder, do not send funds. An operator will confirm your order manually during this preview.":
        'Os pagamentos ainda não estão ativos — este endereço é só um exemplo, não envie fundos. Durante esta prévia, um operador confirma o seu pedido manualmente.',
    'Create an order to see payment details.': 'Crie um pedido para ver os dados de pagamento.',
    'Date': 'Data',
    'Price': 'Preço',
    'PENDING': 'Pendente',

    // ── Terms ─────────────────────────────────────────────────────
    'Terms of Use': 'Termos de Uso',
    'Wyrm-ng residential proxy API. By creating an account or using the service, you agree to these terms.':
        'API de proxy residencial Wyrm-ng. Ao criar uma conta ou usar o serviço, você concorda com estes termos.',
    '1. Your account & access key': '1. Sua conta e chave de acesso',
    'Accounts are identified by a single random access key (UUID). It is your only credential. We store only a hash of it, so':
        'As contas são identificadas por uma única chave de acesso aleatória (UUID). É a sua única credencial. Guardamos apenas um hash dela, então',
    'it cannot be recovered': 'ela não pode ser recuperada',
    '— if you lose it, the account and its data are unrecoverable. You are responsible for keeping it secret and for all activity carried out with it.':
        '— se você perdê-la, a conta e os dados são irrecuperáveis. Você é responsável por mantê-la em segredo e por tudo que for feito com ela.',
    '2. Acceptable Use Policy (AUP)': '2. Política de Uso Aceitável (AUP)',
    'The service is for': 'O serviço é para',
    'lawful data collection': 'coleta de dados lícita',
    "— such as web scraping, crawling, price and content aggregation, and market or ad verification — where you have the right to access the data and comply with the destination's terms and applicable law.":
        '— como web scraping, crawling, agregação de preços e conteúdo, e verificação de mercado ou de anúncios — desde que você tenha o direito de acessar os dados e cumpra os termos do destino e a lei aplicável.',
    'You must not use the service to:': 'Você não pode usar o serviço para:',
    'launch denial-of-service (DoS/DDoS), flooding, amplification or any traffic intended to disrupt a service;':
        'lançar negação de serviço (DoS/DDoS), flooding, amplificação ou qualquer tráfego voltado a derrubar um serviço;',
    'perform port scanning, vulnerability scanning, fuzzing, or any reconnaissance of systems you do not own or are not authorised to test;':
        'fazer varredura de portas, varredura de vulnerabilidades, fuzzing ou qualquer reconhecimento de sistemas que não são seus ou que você não tem autorização para testar;',
    'attempt intrusion, privilege escalation, or exploitation of vulnerabilities; deliver malware, ransomware, or operate botnet/C2 infrastructure;':
        'tentar invasão, escalonamento de privilégios ou exploração de vulnerabilidades; distribuir malware, ransomware ou operar infraestrutura de botnet/C2;',
    'conduct credential stuffing, brute-forcing, account takeover, carding, or bypass authentication or access controls;':
        'fazer credential stuffing, força bruta, sequestro de contas, carding ou burlar autenticação e controles de acesso;',
    'send spam or unsolicited bulk messaging, or run phishing, fraud, or impersonation;':
        'enviar spam ou mensagens em massa não solicitadas, ou aplicar phishing, fraude ou falsidade de identidade;',
    'access, store or distribute child sexual abuse material or other illegal content;':
        'acessar, armazenar ou distribuir material de abuso sexual infantil ou outro conteúdo ilegal;',
    'infringe intellectual-property, privacy or other rights, or harvest personal data unlawfully;':
        'violar propriedade intelectual, privacidade ou outros direitos, ou coletar dados pessoais de forma ilícita;',
    "circumvent another party's security measures, or target the private/local networks of the hosts that carry exit traffic.":
        'contornar as medidas de segurança de terceiros, ou mirar as redes privadas/locais dos anfitriões que carregam o tráfego de saída.',
    'You must obey all applicable laws and the terms of the sites and services you reach through the API.':
        'Você deve obedecer a todas as leis aplicáveis e aos termos dos sites e serviços que acessar pela API.',
    '3. Enforcement': '3. Aplicação',
    'We operate technical controls that refuse private/LAN destinations, reserved ranges and mail ports. We may rate-limit, suspend or terminate accounts that violate this AUP or that generate abuse reports, without refund, and we may preserve and disclose information as required by law or to address abuse. Enforcement does not waive our other rights.':
        'Operamos controles técnicos que recusam destinos privados/LAN, faixas reservadas e portas de e-mail. Podemos limitar a taxa, suspender ou encerrar contas que violem esta AUP ou que gerem denúncias de abuso, sem reembolso, e podemos preservar e divulgar informações quando exigido por lei ou para conter abusos. A aplicação destas regras não afasta os nossos demais direitos.',
    '4. Proxy requests & data allowance': '4. Pedidos de proxy e franquia de dados',
    'You request a proxy from the dashboard, choosing a data allowance (in gigabytes) and how traffic exits. An operator reviews each request and may approve or decline it at their discretion. An approved allowance is consumed by traffic (upload + download) and does not expire by time; when it is used up, active sessions stop and new requests are refused until a new proxy is approved.':
        'Você pede um proxy pelo painel, escolhendo uma franquia de dados (em gigabytes) e como o tráfego sai. Um operador analisa cada pedido e pode aprovar ou recusar, a seu critério. A franquia aprovada é consumida pelo tráfego (upload + download) e não expira por tempo; quando acaba, as sessões ativas param e novos pedidos são recusados até um novo proxy ser aprovado.',
    '5. Residential network participants': '5. Participantes da rede residencial',
    'Traffic exits through third-party residential connections whose operators participate with consent. You must not do anything that harms those hosts, their networks, or their standing with their providers. Abuse that endangers participants is treated as a serious violation.':
        'O tráfego sai por conexões residenciais de terceiros cujos operadores participam com consentimento. Você não pode fazer nada que prejudique esses anfitriões, suas redes ou sua situação junto aos provedores. Abuso que coloque os participantes em risco é tratado como violação grave.',
    '6. No warranty; limitation of liability': '6. Sem garantia; limitação de responsabilidade',
    'The service is provided "as is", without warranties of availability, fitness or non-interruption. To the maximum extent permitted by law, we are not liable for indirect or consequential damages, or for your use of data obtained through the service.':
        'O serviço é fornecido "como está", sem garantias de disponibilidade, adequação ou continuidade. Na máxima extensão permitida por lei, não nos responsabilizamos por danos indiretos ou consequenciais, nem pelo uso que você faz dos dados obtidos pelo serviço.',
    '7. Changes': '7. Alterações',
    'We may update these terms; continued use after a change means you accept the updated terms.':
        'Podemos atualizar estes termos; continuar usando após uma alteração significa que você aceita os termos atualizados.',
    'This is a product document for the Wyrm-ng service and is not legal advice. See also our':
        'Este é um documento do produto Wyrm-ng e não constitui aconselhamento jurídico. Veja também a nossa',

    // ── Privacy ───────────────────────────────────────────────────
    'Privacy Policy': 'Política de Privacidade',
    'What Wyrm-ng records, why, and what it does not do with your traffic.':
        'O que o Wyrm-ng registra, por quê, e o que ele não faz com o seu tráfego.',
    '1. Account data': '1. Dados da conta',
    'We deliberately collect as little as possible. An account has no name, email or phone. We store a':
        'Coletamos de propósito o mínimo possível. Uma conta não tem nome, e-mail nem telefone. Guardamos um',
    'hash': 'hash',
    'of your access key (never the key itself), a public reference, and your proxy requests (the data allowance and exit mode you asked for, and whether they were approved or declined).':
        'da sua chave de acesso (nunca a chave em si), uma referência pública e os seus pedidos de proxy (a franquia e o modo de saída que você pediu, e se foram aprovados ou recusados).',
    '2. Operational logs we keep': '2. Logs operacionais que mantemos',
    'To bill by the gigabyte, prevent abuse, power your usage dashboard and the 80%-usage alert, and troubleshoot, we record':
        'Para cobrar por gigabyte, evitar abusos, alimentar o seu painel de consumo e o alerta de 80%, e resolver problemas, registramos',
    'session metadata': 'metadados de sessão',
    'for each request:': 'de cada requisição:',
    'timestamps, duration, and the exit device/IP used;': 'horários, duração e o dispositivo/IP de saída usado;',
    'destination host and port, and the protocol;': 'host e porta de destino, e o protocolo;',
    'bytes transferred (upload/download), aggregated into hourly and per-account totals;':
        'bytes transferidos (upload/download), somados em totais por hora e por conta;',
    'the source IP you connect from.': 'o IP de origem de onde você se conecta.',
    'not': 'não',
    'inspect, retain or sell the': 'inspecionamos, retemos nem vendemos o',
    'content': 'conteúdo',
    'of your traffic. Request and response bodies pass through the proxy and are not stored. We are not a "no-logs" service — the metadata above is required to bill and to keep the network safe — but your payloads are yours.':
        'do seu tráfego. Os corpos de requisição e resposta só passam pelo proxy e não são armazenados. Não somos um serviço "sem logs" — os metadados acima são necessários para cobrar e manter a rede segura — mas o conteúdo que você trafega é seu.',
    '3. Retention': '3. Retenção',
    'Session metadata and usage totals are kept for a limited period needed for billing, dispute resolution and abuse handling, then reduced or removed. Aggregated, non-identifying totals may be kept longer.':
        'Os metadados de sessão e os totais de consumo são mantidos por um período limitado, necessário para cobrança, resolução de disputas e tratamento de abusos, e depois reduzidos ou removidos. Totais agregados e não identificáveis podem ser mantidos por mais tempo.',
    '4. Sharing': '4. Compartilhamento',
    'We do not sell your data. We disclose information only when required by law, to respond to valid legal process, or to investigate and stop abuse that violates our':
        'Não vendemos os seus dados. Só divulgamos informações quando exigido por lei, para responder a um processo legal válido, ou para investigar e conter abusos que violem os nossos',
    '— including protecting the residential participants who carry exit traffic.':
        '— inclusive para proteger os participantes residenciais que carregam o tráfego de saída.',
    '5. Security': '5. Segurança',
    'Access keys are stored only as hashes. In production the API is served over HTTPS. Because your key is the only credential and cannot be recovered, keeping it secret is essential to your privacy and security.':
        'As chaves de acesso são guardadas apenas como hashes. Em produção, a API é servida por HTTPS. Como a sua chave é a única credencial e não pode ser recuperada, mantê-la em segredo é essencial para a sua privacidade e segurança.',
    '6. Changes': '6. Alterações',
    'We may update this policy; the current version always applies to ongoing use.':
        'Podemos atualizar esta política; a versão atual sempre se aplica ao uso contínuo.',
    'This is a product document for the Wyrm-ng service and is not legal advice.':
        'Este é um documento do produto Wyrm-ng e não constitui aconselhamento jurídico.',

    // ── Flow diagram + globe (SVG) ────────────────────────────────
    'YOUR CODE': 'SEU CÓDIGO',
    'RESIDENTIAL': 'RESIDENCIAL',
    'TARGET SITE': 'SITE DE DESTINO',
    'any language': 'qualquer linguagem',
    'home line · BR': 'linha residencial · BR',
    'sees the exit IP': 'vê o IP de saída',
    'JSON request': 'req. JSON',
    'TLS tunnel': 'túnel TLS',
    'REQUEST IN →': 'REQUISIÇÃO →',
    '← RESPONSE OUT': '← RESPOSTA',
    'exit pool — brazil': 'pool de saída — brasil',

    // ── Shared status labels (proxy + session) ────────────────────
    'Active': 'Ativa',
    'Suspended': 'Suspensa',
    'Exhausted': 'Esgotada',
    'Revoked': 'Revogada',
    'Inactive': 'Inativa',
    'Closed': 'Encerrada',
    'Can open new sessions': 'Pode abrir novas sessões',
    'New connections temporarily blocked': 'Novas conexões temporariamente bloqueadas',
    'The data allowance ran out; the account can no longer be used':
        'A franquia de dados acabou; a conta não pode mais ser usada',
    'Credential permanently revoked': 'Credencial revogada permanentemente',
};
