/**
 * "Add to Google Wallet" — the Lealtad tab's wallet action on Android.
 *
 * The button is Google's own artwork, exactly as Google supplies it: the
 * condensed badge from its brand guidelines
 * (https://developers.google.com/wallet/retail/loyalty-cards/resources/brand-guidelines).
 * The two files in assets/wallet/google are Google's, byte for byte — the
 * same two the web card serves. Those guidelines forbid redrawing,
 * recolouring or re-wording the button and ask for at least 48dp of height
 * and 8dp of clear space, so this is the one object on the tab that does not
 * follow the theme. If Google updates the artwork, replace the files; never
 * edit them. And if the artwork cannot be drawn, the action is not offered
 * at all: no home-made button stands in for Google's.
 */

import { Image } from 'expo-image';
import React, { useState } from 'react';
import { Pressable, StyleSheet, Text, View, useWindowDimensions } from 'react-native';

import { useGoogleWalletSave, type GoogleWalletSaveStatus } from '../lib/loyalty';
import { color, space, type } from '../lib/theme';

/** Both translations are 55 high as supplied; only the width differs. */
const BADGE_HEIGHT = 55;

const BADGE = {
	es: {
		source: require('../../assets/wallet/google/add-to-google-wallet-es-419.svg'),
		width: 239,
		// Read aloud in place of the artwork, so each says what its artwork says.
		label: 'Agregar a la Billetera de Google',
	},
	en: {
		source: require('../../assets/wallet/google/add-to-google-wallet-en-US.svg'),
		width: 199,
		label: 'Add to Google Wallet',
	},
} as const;

/**
 * The line under the button, in the app's language and the web card's words
 * (CardPage::strings in haramara-core). It never names the product — Google's
 * artwork already does, as "Billetera de Google" — and never says what earns
 * a stamp or promises a reward.
 */
const NOTE: Record<GoogleWalletSaveStatus, string> = {
	idle: 'Ahí la tarjeta se actualiza sola con cada sello.',
	busy: 'Un momento…',
	error: 'No pudimos preparar tu pase. Inténtalo de nuevo en un momento.',
};

/**
 * Which of Google's translations to show. Google's own Android assets follow
 * the phone's language, so this does too: its English badge on a phone set
 * to English, otherwise the Latin American Spanish one — the app's language.
 */
function badgeLanguage(): keyof typeof BADGE {
	try {
		return /^en\b/i.test(new Intl.DateTimeFormat().resolvedOptions().locale) ? 'en' : 'es';
	} catch {
		return 'es';
	}
}

export function GoogleWalletAction({ token }: { token: string }) {
	const { status, save } = useGoogleWalletSave();
	const [language] = useState(badgeLanguage);
	const [artworkFailed, setArtworkFailed] = useState(false);
	const { fontScale } = useWindowDimensions();

	if (artworkFailed) return null;

	const badge = BADGE[language];
	const busy = status === 'busy';
	// Google's Android layout sizes this button in sp. Grow with the phone's
	// text size, never shrink below the supplied size, and keep its proportions:
	// the column's width is the ceiling, and the height follows the width.
	const width = badge.width * Math.max(1, fontScale);

	return (
		<View style={styles.action}>
			<Pressable
				accessibilityRole="button"
				accessibilityLabel={badge.label}
				accessibilityState={{ disabled: busy, busy }}
				disabled={busy}
				onPress={() => void save(token)}
				style={({ pressed }) => [
					styles.badge,
					{ width, aspectRatio: badge.width / BADGE_HEIGHT },
					pressed && styles.badgePressed,
					busy && styles.badgeBusy,
				]}
			>
				<Image
					source={badge.source}
					contentFit="contain"
					style={styles.artwork}
					onError={() => setArtworkFailed(true)}
				/>
			</Pressable>

			{/* One line, always there: the hint, then whatever the tap has to say. */}
			<Text accessibilityLiveRegion="polite" style={[styles.note, status === 'error' && styles.noteError]}>
				{NOTE[status]}
			</Text>
		</View>
	);
}

const styles = StyleSheet.create({
	// 12dp from button to line (Google asks for 8 clear on every side); the
	// tab's own 16dp gap and 20dp margins clear the rest.
	action: { alignItems: 'center', gap: space(3) },
	badge: { maxWidth: '100%' },
	// The app's pressed and waiting voices — the artwork itself is never touched.
	badgePressed: { opacity: 0.85 },
	badgeBusy: { opacity: 0.4 },
	artwork: { width: '100%', height: '100%' },
	note: { color: color.textSoft, fontSize: type.small, lineHeight: 20, textAlign: 'center' },
	noteError: { color: color.danger },
});
