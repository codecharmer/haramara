/**
 * Lealtad Haramara — device-registered QR card.
 *
 * The card is anonymous: a stable device key is generated once, the server
 * answers with a signed card token (see Loyalty\Members in haramara-core),
 * and the token is what the QR encodes. Registration is idempotent, so a
 * reinstall with the same stored device key recovers the same card; a lost
 * token re-registers transparently.
 */

import AsyncStorage from '@react-native-async-storage/async-storage';
import { useQuery } from '@tanstack/react-query';
import type { LoyaltyCard } from '@haramara/api-client';
import * as Updates from 'expo-updates';
import { useRef, useState } from 'react';
import { Linking } from 'react-native';

import { appApi } from './api';

const DEVICE_KEY = 'haramara_loyalty_device_v1';
const TOKEN_KEY = 'haramara_loyalty_token_v1';

function randomKey(): string {
	let out = '';
	for (let i = 0; i < 32; i += 1) {
		out += Math.floor(Math.random() * 16).toString(16);
	}
	return `${Date.now().toString(16)}-${out}`;
}

async function deviceKey(): Promise<string> {
	const existing = await AsyncStorage.getItem(DEVICE_KEY);
	if (existing) return existing;
	const fresh = randomKey();
	await AsyncStorage.setItem(DEVICE_KEY, fresh);
	return fresh;
}

async function fetchCard(): Promise<LoyaltyCard> {
	const token = await AsyncStorage.getItem(TOKEN_KEY);

	if (token) {
		try {
			const card = await appApi.loyaltyCard(token);
			return { ...card, token };
		} catch {
			// Unknown/invalid token (e.g. server reset) — fall through and
			// re-register with the stable device key.
		}
	}

	const card = await appApi.loyaltyRegister(await deviceKey());
	await AsyncStorage.setItem(TOKEN_KEY, card.token);
	return card;
}

/** The member's card; refetches on focus so bar stamps appear promptly. */
export function useLoyaltyCard() {
	return useQuery({
		queryKey: ['loyalty', 'card'],
		queryFn: fetchCard,
		staleTime: 30_000,
	});
}

/**
 * The update channel of the one build profile allowed to preview Google
 * Wallet. Must match `build.google-wallet-preview.channel` in eas.json.
 */
const GOOGLE_WALLET_PREVIEW_CHANNEL = 'google-wallet-preview';

/**
 * The team's way to the Google Wallet button while the server holds it back
 * from guests (demo mode, before Google's approval): the app's counterpart
 * of the web card's `?google-wallet=1`. See docs/google-wallet.md.
 *
 * A build-time switch, off unless EXPO_PUBLIC_GOOGLE_WALLET_PREVIEW is "1"
 * when the bundle is made — and even then honoured in only two places: a
 * development session (the bundle is served from a developer's own machine)
 * and a binary built on the `google-wallet-preview` profile, recognised by
 * its update channel. The channel belongs to the binary, not to the bundle,
 * so a store build ignores the variable wherever it comes from: its own
 * profile, a hosted variable, a stray .env, or an update published with it
 * set. Anything else — no channel, any other channel — is off.
 */
export const GOOGLE_WALLET_PREVIEW =
	process.env.EXPO_PUBLIC_GOOGLE_WALLET_PREVIEW === '1' &&
	(__DEV__ || Updates.channel === GOOGLE_WALLET_PREVIEW_CHANNEL);

/** Google's own save address: the only kind of link this app hands the phone. */
const GOOGLE_SAVE_URL = 'https://pay.google.com/gp/v/save/';

/**
 * How long a save link may take. The server creates the pass at Google on
 * the way (up to a few calls of 8 s each, see Loyalty\GoogleWallet), and
 * fetch on a phone has no time limit of its own.
 */
const GOOGLE_SAVE_TIMEOUT_MS = 30_000;

export type GoogleWalletSaveStatus = 'idle' | 'busy' | 'error';

/** Settles with the promise, or rejects once `ms` have passed; a late answer is then dropped. */
function within<T>(promise: Promise<T>, ms: number): Promise<T> {
	return new Promise<T>((resolve, reject) => {
		const timer = setTimeout(() => reject(new Error('timeout')), ms);
		promise.then(
			(value) => {
				clearTimeout(timer);
				resolve(value);
			},
			(error: unknown) => {
				clearTimeout(timer);
				reject(error);
			},
		);
	});
}

/**
 * "Add to Google Wallet": ask the server for this card's save link, then
 * hand the phone over to Google with it. One tap is one request — `save`
 * does nothing while one is in flight — and anything that goes wrong (no
 * connection, the server's 503 while unconfigured, a link that is not
 * Google's, no app to open it) ends in `error`, ready to be tried again.
 */
export function useGoogleWalletSave() {
	const [status, setStatus] = useState<GoogleWalletSaveStatus>('idle');
	// State lands a render late; the ref is what stops a second tap in the same beat.
	const inFlight = useRef(false);

	async function save(token: string) {
		if (inFlight.current) return;
		inFlight.current = true;
		setStatus('busy');

		try {
			const link = await within(appApi.loyaltyGoogleWalletLink(token), GOOGLE_SAVE_TIMEOUT_MS);
			const url = link?.save_url;
			if (typeof url !== 'string' || !url.startsWith(GOOGLE_SAVE_URL)) {
				throw new Error('unexpected save link');
			}
			await Linking.openURL(url);
			setStatus('idle');
		} catch {
			setStatus('error');
		} finally {
			inFlight.current = false;
		}
	}

	return { status, save };
}
