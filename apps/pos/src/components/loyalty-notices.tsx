/**
 * Avisos at the counter: write a short notice and send it to the passes guests
 * keep in their wallets — all of them, or the one card that was just scanned.
 *
 * The server owns every rule (who may send, the length, the refusal of a text
 * the pass already shows); this screen only makes the consequences visible
 * before the button is pressed: how many phones it reaches, and that a
 * lock-screen notification cannot be taken back.
 */

import { ApiError, newIdempotencyKey, type LoyaltyNotice } from '@haramara/api-client';
import { useQuery, useQueryClient } from '@tanstack/react-query';
import * as Haptics from 'expo-haptics';
import React, { useCallback, useEffect, useRef, useState } from 'react';
import {
	ActivityIndicator,
	KeyboardAvoidingView,
	Pressable,
	RefreshControl,
	ScrollView,
	StyleSheet,
	Text,
	TextInput,
	useWindowDimensions,
	View,
} from 'react-native';

import { needsAuthorization } from '../lib/adjust';
import { usePosApi } from '../lib/auth';
import { confirmDialog } from '../lib/dialog';
import { color, radius, space, type } from '../lib/theme';

/** The one card a notice is addressed to, when it is not for everybody. */
export interface NoticeTarget {
	token: string;
	memberKey: string;
}

interface Props {
	target: NoticeTarget | null;
	/** Go back to addressing every pass. */
	onClearTarget: () => void;
	/**
	 * Ask a supervisor to approve the send. Resolves with the authorization, or
	 * null when the sheet was dismissed. The sheet lives on the screen, not
	 * here, so it covers the whole tab.
	 */
	requestSupervisor: (actionLabel: string) => Promise<string | null>;
}

type Result = { tone: 'good' | 'attention' | 'danger'; message: string };

const QUERY_KEY = 'loyalty-notices';

/** Until the server says otherwise (Loyalty\Notices::MAX_LENGTH). */
const DEFAULT_MAX = 160;

const whenFormat = new Intl.DateTimeFormat('es-MX', {
	day: 'numeric',
	month: 'short',
	hour: '2-digit',
	minute: '2-digit',
	// The 24-hour clock wp-admin's own history of these notices uses.
	hourCycle: 'h23',
});

/**
 * How staff tell one anonymous card from another: the short code wp-admin's
 * notice history shows for it (Admin\\Loyalty), so both screens name a card
 * the same way.
 */
export function cardCode(memberKey: string): string {
	return memberKey.slice(0, 8).toUpperCase();
}

function phones(n: number): string {
	return n === 1 ? '1 teléfono' : `${n} teléfonos`;
}

/** What to tell the sender about the notice that just went out. */
function describe(sent: LoyaltyNotice): Result {
	if (!sent.done) {
		return {
			tone: 'good',
			message: `Aviso en camino: ${sent.sent} de ${phones(sent.total)} hasta ahora. El resto sale solo en los próximos minutos.`,
		};
	}
	if (sent.sent === 0) {
		// Recorded, but nothing took it: say so instead of "sent".
		return {
			tone: 'attention',
			message:
				'El aviso quedó guardado en la tarjeta, pero no se pudo entregar a ningún teléfono ahora. Para volver a intentarlo, envíalo con otro texto.',
		};
	}
	return { tone: 'good', message: `Aviso enviado a ${sent.sent} de ${phones(sent.total)}.` };
}

function deliveryLabel(n: LoyaltyNotice): string {
	if (!n.done) return 'Enviando…';
	if (n.sent === 0) return 'Sin entregar';
	return `${n.sent} de ${phones(n.total)}`;
}

export function LoyaltyNotices({ target, onClearTarget, requestSupervisor }: Props) {
	const api = usePosApi();
	const queryClient = useQueryClient();
	const { width } = useWindowDimensions();
	const twoPane = width >= 760;

	const [text, setText] = useState('');
	const [textEn, setTextEn] = useState('');
	const [showEn, setShowEn] = useState(false);
	const [busy, setBusy] = useState(false);
	const [result, setResult] = useState<Result | null>(null);
	// One key per logical send, held across a retry and a supervisor step-up
	// so a notice that did go out is answered, not sent again.
	const sendKey = useRef<string | null>(null);

	const overview = useQuery({
		queryKey: [QUERY_KEY, target?.token ?? ''],
		queryFn: () => api.loyaltyNotices(target?.token),
		// A 4xx is an answer, not a blip: show it instead of asking again.
		retry: (count, error) => !(error instanceof ApiError && error.status >= 400 && error.status < 500) && count < 1,
		// While a delivery is still going out, keep its row honest.
		refetchInterval: (query) => (query.state.data?.notices.some((n) => !n.done) ? 5000 : false),
	});

	// A different text or a different recipient is a different send.
	useEffect(() => {
		sendKey.current = null;
	}, [text, textEn, target?.token]);

	const max = overview.data?.max_length ?? DEFAULT_MAX;
	const reach = overview.data?.reach;
	const body = text.trim();
	const canSend = body !== '' && !busy && reach !== undefined && reach > 0;

	const attempt = useCallback(async (): Promise<void> => {
		sendKey.current ??= newIdempotencyKey();
		let authorization: string | undefined;

		for (;;) {
			try {
				const sent = await api.loyaltyNotice({
					text: body,
					textEn: textEn.trim(),
					token: target?.token,
					authorization,
					idempotencyKey: sendKey.current,
				});
				void Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success);
				setText('');
				setTextEn('');
				setShowEn(false);
				setResult(describe(sent));
				void queryClient.invalidateQueries({ queryKey: [QUERY_KEY] });
				return;
			} catch (e) {
				// The server said a supervisor must approve it: ask once, then
				// send again under the same key.
				if (authorization === undefined && needsAuthorization(e)) {
					const approved = await requestSupervisor(
						target ? `enviar un aviso a la tarjeta ${cardCode(target.memberKey)}` : 'enviar un aviso a todos los pases',
					);
					if (approved === null) return;
					authorization = approved;
					continue;
				}
				void Haptics.notificationAsync(Haptics.NotificationFeedbackType.Error);
				setResult({
					tone: 'danger',
					message: e instanceof ApiError ? e.message : 'No se pudo enviar. Revisa la conexión e inténtalo de nuevo.',
				});
				return;
			}
		}
	}, [api, body, textEn, target, queryClient, requestSupervisor]);

	const send = useCallback(async () => {
		setBusy(true);
		setResult(null);
		try {
			await attempt();
		} finally {
			setBusy(false);
		}
	}, [attempt]);

	const confirm = useCallback(() => {
		if (!canSend || reach === undefined) return;
		confirmDialog({
			title: target ? `¿Enviar a la tarjeta ${cardCode(target.memberKey)}?` : `¿Enviar a ${phones(reach)}?`,
			message: `«${body}»\n\nLlega a la pantalla de bloqueo y no se puede retirar.`,
			confirmText: 'Enviar',
			onConfirm: () => void send(),
		});
	}, [canSend, reach, target, body, send]);

	// ---- Who it reaches -------------------------------------------------

	let reachLine: { text: string; blocked: boolean };
	if (reach === undefined) {
		reachLine = { text: 'Contando los teléfonos con la tarjeta en Wallet…', blocked: false };
	} else if (target) {
		reachLine =
			reach > 0
				? { text: `Esta tarjeta está en ${phones(reach)}.`, blocked: false }
				: { text: 'Esta tarjeta no está en Wallet: no hay teléfono al que avisar.', blocked: true };
	} else {
		reachLine =
			reach > 0
				? { text: `Llega a ${phones(reach)} con la tarjeta en Wallet.`, blocked: false }
				: { text: 'Todavía nadie tiene la tarjeta en Wallet: no hay teléfonos a los que avisar.', blocked: true };
	}

	if (overview.isError && !overview.data) {
		const failure = overview.error instanceof ApiError ? overview.error : null;
		return (
			<View style={styles.center}>
				<Text style={styles.softCentered}>
					{failure?.code === 'rest_no_route'
						? 'Este servidor todavía no admite avisos desde el POS. Hay que actualizar el sitio.'
						: target && (failure?.status === 403 || failure?.status === 404)
							? 'Esa tarjeta ya no es válida. Vuelve a escanearla.'
							: 'No se pudieron cargar los avisos. Revisa la conexión.'}
				</Text>
				<Pressable accessibilityRole="button" style={styles.retry} onPress={() => void overview.refetch()}>
					<Text style={styles.retryText}>Reintentar</Text>
				</Pressable>
				{target && (
					<Pressable accessibilityRole="button" onPress={onClearTarget} hitSlop={8}>
						<Text style={styles.link}>Avisar a todos los pases</Text>
					</Pressable>
				)}
			</View>
		);
	}

	const compose = (
		<View style={[styles.compose, twoPane && styles.composeWide]}>
			<View style={styles.toRow}>
				<Text style={styles.label}>Para</Text>
				<View style={styles.toValue}>
					<Text style={styles.toText}>{target ? `Tarjeta · ${cardCode(target.memberKey)}` : 'Todos los pases'}</Text>
					{target && (
						<Pressable accessibilityRole="button" onPress={onClearTarget} hitSlop={8}>
							<Text style={styles.link}>Cambiar a todos</Text>
						</Pressable>
					)}
				</View>
			</View>
			<Text style={[styles.reach, reachLine.blocked && styles.reachBlocked]}>{reachLine.text}</Text>

			<View style={styles.field}>
				<View style={styles.fieldHead}>
					<Text style={styles.label}>Aviso</Text>
					<Text style={styles.count}>
						{text.length}/{max}
					</Text>
				</View>
				<TextInput
					style={styles.input}
					value={text}
					onChangeText={setText}
					maxLength={max}
					multiline
					editable={!busy}
					accessibilityLabel="Aviso"
					placeholder="Lo que quieres que lean en su pantalla de bloqueo"
					placeholderTextColor={color.textSoft}
				/>
			</View>

			{showEn ? (
				<View style={styles.field}>
					<View style={styles.fieldHead}>
						<Text style={styles.label}>En inglés (opcional)</Text>
						<Text style={styles.count}>
							{textEn.length}/{max}
						</Text>
					</View>
					<TextInput
						style={styles.input}
						value={textEn}
						onChangeText={setTextEn}
						maxLength={max}
						multiline
						editable={!busy}
						accessibilityLabel="Aviso en inglés"
						placeholder="Para los teléfonos en inglés. Vacío: reciben el aviso en español."
						placeholderTextColor={color.textSoft}
					/>
				</View>
			) : (
				<Pressable accessibilityRole="button" onPress={() => setShowEn(true)} hitSlop={8} style={styles.linkRow}>
					<Text style={styles.link}>Agregar versión en inglés</Text>
				</Pressable>
			)}

			{overview.data?.needs_supervisor && (
				<Text style={styles.soft}>Un supervisor tendrá que autorizarlo con su NIP.</Text>
			)}

			<Pressable
				accessibilityRole="button"
				accessibilityState={{ disabled: !canSend, busy }}
				disabled={!canSend}
				onPress={confirm}
				style={({ pressed }) => [styles.primary, !canSend && styles.disabled, pressed && styles.pressed]}
			>
				{busy ? <ActivityIndicator color={color.bg} /> : <Text style={styles.primaryText}>Enviar aviso</Text>}
			</Pressable>

			{/* Always present, so a message never shifts the button. */}
			<Text
				accessibilityLiveRegion="polite"
				style={[styles.result, result && { color: color[result.tone] }]}
			>
				{result?.message ?? ' '}
			</Text>

			{!target && (
				<Text style={styles.soft}>
					Para probarlo en un solo teléfono, escanea esa tarjeta en «Tarjetas» y toca «Enviarle un aviso».
				</Text>
			)}
		</View>
	);

	const notices = overview.data?.notices ?? [];
	const history = (
		<View style={[styles.history, twoPane && styles.historyWide]}>
			<Text style={styles.sectionHeading}>Últimos avisos</Text>
			{overview.isPending ? (
				<Text style={styles.soft}>Cargando…</Text>
			) : notices.length === 0 ? (
				<Text style={styles.soft}>
					Aún no se ha enviado ningún aviso. El primero aparece aquí con los teléfonos a los que llegó.
				</Text>
			) : (
				notices.map((n) => (
					<View key={n.id} style={styles.notice}>
						<Text style={styles.noticeText}>{n.text}</Text>
						<Text style={styles.noticeMeta}>
							{whenFormat.format(new Date(n.time * 1000))}
							{' · '}
							{n.card !== '' ? `Tarjeta · ${cardCode(n.card)}` : 'Todos los pases'}
							{' · '}
							<Text style={n.done && n.sent === 0 ? styles.noticeFailed : undefined}>{deliveryLabel(n)}</Text>
							{n.by !== '' ? ` · ${n.by}` : ''}
						</Text>
					</View>
				))
			)}
		</View>
	);

	return (
		<KeyboardAvoidingView behavior="padding" style={styles.fill}>
			<ScrollView
				contentContainerStyle={[styles.content, twoPane && styles.contentWide]}
				keyboardShouldPersistTaps="handled"
				refreshControl={
					<RefreshControl
						refreshing={overview.isRefetching && !overview.isPending}
						onRefresh={() => void overview.refetch()}
						tintColor={color.accentDeep}
					/>
				}
			>
				{compose}
				{history}
			</ScrollView>
		</KeyboardAvoidingView>
	);
}

const styles = StyleSheet.create({
	fill: { flex: 1 },
	content: { gap: space(8), paddingBottom: space(10) },
	contentWide: { flexDirection: 'row', alignItems: 'flex-start', gap: space(10) },
	center: { flex: 1, alignItems: 'center', justifyContent: 'center', padding: space(8), gap: space(4) },
	softCentered: { color: color.textSoft, fontSize: type.body, lineHeight: 22, textAlign: 'center', maxWidth: 420 },

	compose: { gap: space(3) },
	composeWide: { flex: 1, maxWidth: 520 },
	toRow: { flexDirection: 'row', alignItems: 'baseline', gap: space(3) },
	toValue: { flex: 1, flexDirection: 'row', alignItems: 'baseline', flexWrap: 'wrap', columnGap: space(4), rowGap: space(1) },
	toText: { color: color.text, fontSize: type.title, fontWeight: '600' },
	label: { color: color.textSoft, fontSize: type.small, fontWeight: '600' },
	reach: { color: color.textSoft, fontSize: type.small, lineHeight: 19 },
	reachBlocked: { color: color.attention },

	field: { gap: space(1.5), marginTop: space(2) },
	fieldHead: { flexDirection: 'row', alignItems: 'baseline', justifyContent: 'space-between' },
	count: { color: color.textSoft, fontSize: type.small, fontVariant: ['tabular-nums'] },
	input: {
		minHeight: 96,
		backgroundColor: color.surface,
		borderWidth: 1,
		borderColor: color.hairline,
		borderRadius: radius.control,
		color: color.text,
		paddingHorizontal: space(4),
		paddingTop: space(3),
		paddingBottom: space(3),
		fontSize: type.body,
		lineHeight: 22,
		textAlignVertical: 'top',
	},
	linkRow: { alignSelf: 'flex-start', paddingVertical: space(1) },
	link: { color: color.accentDeep, fontSize: type.small, fontWeight: '600' },
	soft: { color: color.textSoft, fontSize: type.small, lineHeight: 19 },

	primary: {
		backgroundColor: color.accent,
		borderRadius: radius.control,
		// A fixed height, so swapping the label for the spinner moves nothing.
		minHeight: 48,
		paddingHorizontal: space(8),
		alignItems: 'center',
		justifyContent: 'center',
		marginTop: space(2),
	},
	primaryText: { color: color.bg, fontWeight: '700', fontSize: type.body },
	disabled: { opacity: 0.4 },
	pressed: { opacity: 0.8 },
	result: { color: color.textSoft, fontSize: type.small, lineHeight: 19, minHeight: 19 },

	history: { gap: space(3) },
	historyWide: { flex: 1 },
	sectionHeading: { color: color.accentDeep, fontSize: type.small, fontWeight: '700' },
	notice: {
		borderTopWidth: 1,
		borderTopColor: color.hairline,
		paddingTop: space(3),
		gap: space(1),
	},
	noticeText: { color: color.text, fontSize: type.body, lineHeight: 22 },
	noticeMeta: { color: color.textSoft, fontSize: type.small, lineHeight: 19 },
	noticeFailed: { color: color.attention },

	retry: {
		backgroundColor: color.text,
		borderRadius: radius.control,
		paddingHorizontal: space(5),
		paddingVertical: space(2.5),
	},
	retryText: { color: color.surface, fontWeight: '700', fontSize: type.small },
});
