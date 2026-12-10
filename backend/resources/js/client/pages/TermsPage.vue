<script setup>
import { RouterLink } from 'vue-router';
import { ArrowLeft } from 'lucide-vue-next';
import { t } from '../lib/i18n';
import LangToggle from '../components/LangToggle.vue';
</script>

<template>
    <div class="mx-auto max-w-3xl px-4 py-10">
        <div class="mb-6 flex items-center justify-between">
            <RouterLink :to="{ name: 'landing' }" class="inline-flex items-center gap-1 text-sm text-slate-500 hover:text-slate-900"><ArrowLeft class="size-4" /> {{ t('Back') }}</RouterLink>
            <LangToggle />
        </div>
        <h1 class="text-2xl font-bold text-slate-950">{{ t('Terms of Use') }}</h1>
        <p class="mt-1 text-sm text-slate-500">{{ t('Wyrm-ng residential proxy API. By creating an account or using the service, you agree to these terms.') }}</p>

        <div class="mt-8 space-y-7 text-sm leading-relaxed text-slate-600">
            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('1. Your account & access key') }}</h2>
                <p>{{ t('Accounts are identified by a single random access key (UUID). It is your only credential. We store only a hash of it, so') }} <strong class="text-slate-900">{{ t('it cannot be recovered') }}</strong> {{ t('— if you lose it, the account and its data are unrecoverable. You are responsible for keeping it secret and for all activity carried out with it.') }}</p>
            </section>

            <section class="rounded-md border border-brand-100 bg-accent-dim/30 p-5">
                <h2 class="mb-2 text-base font-semibold text-accent-strong">{{ t('2. Acceptable Use Policy (AUP)') }}</h2>
                <p class="mb-3">{{ t('The service is for') }} <strong class="text-slate-900">{{ t('lawful data collection') }}</strong> {{ t("— such as web scraping, crawling, price and content aggregation, and market or ad verification — where you have the right to access the data and comply with the destination's terms and applicable law.") }}</p>
                <p class="mb-2 font-medium text-slate-900">{{ t('You must not use the service to:') }}</p>
                <ul class="list-disc space-y-1 pl-5">
                    <li>{{ t('launch denial-of-service (DoS/DDoS), flooding, amplification or any traffic intended to disrupt a service;') }}</li>
                    <li>{{ t('perform port scanning, vulnerability scanning, fuzzing, or any reconnaissance of systems you do not own or are not authorised to test;') }}</li>
                    <li>{{ t('attempt intrusion, privilege escalation, or exploitation of vulnerabilities; deliver malware, ransomware, or operate botnet/C2 infrastructure;') }}</li>
                    <li>{{ t('conduct credential stuffing, brute-forcing, account takeover, carding, or bypass authentication or access controls;') }}</li>
                    <li>{{ t('send spam or unsolicited bulk messaging, or run phishing, fraud, or impersonation;') }}</li>
                    <li>{{ t('access, store or distribute child sexual abuse material or other illegal content;') }}</li>
                    <li>{{ t('infringe intellectual-property, privacy or other rights, or harvest personal data unlawfully;') }}</li>
                    <li>{{ t("circumvent another party's security measures, or target the private/local networks of the hosts that carry exit traffic.") }}</li>
                </ul>
                <p class="mt-3">{{ t('You must obey all applicable laws and the terms of the sites and services you reach through the API.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('3. Enforcement') }}</h2>
                <p>{{ t('We operate technical controls that refuse private/LAN destinations, reserved ranges and mail ports. We may rate-limit, suspend or terminate accounts that violate this AUP or that generate abuse reports, without refund, and we may preserve and disclose information as required by law or to address abuse. Enforcement does not waive our other rights.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('4. Proxy requests & data allowance') }}</h2>
                <p>{{ t('You request a proxy from the dashboard, choosing a data allowance (in gigabytes) and how traffic exits. An operator reviews each request and may approve or decline it at their discretion. An approved allowance is consumed by traffic (upload + download) and does not expire by time; when it is used up, active sessions stop and new requests are refused until a new proxy is approved.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('5. Residential network participants') }}</h2>
                <p>{{ t('Traffic exits through third-party residential connections whose operators participate with consent. You must not do anything that harms those hosts, their networks, or their standing with their providers. Abuse that endangers participants is treated as a serious violation.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('6. No warranty; limitation of liability') }}</h2>
                <p>{{ t('The service is provided "as is", without warranties of availability, fitness or non-interruption. To the maximum extent permitted by law, we are not liable for indirect or consequential damages, or for your use of data obtained through the service.') }}</p>
            </section>

            <section>
                <h2 class="mb-2 text-base font-semibold text-slate-900">{{ t('7. Changes') }}</h2>
                <p>{{ t('We may update these terms; continued use after a change means you accept the updated terms.') }}</p>
            </section>

            <p class="border-t border-line pt-5 text-xs text-slate-500">{{ t('This is a product document for the Wyrm-ng service and is not legal advice. See also our') }} <RouterLink :to="{ name: 'privacy' }" class="text-accent">{{ t('Privacy Policy') }}</RouterLink>.</p>
        </div>
    </div>
</template>
