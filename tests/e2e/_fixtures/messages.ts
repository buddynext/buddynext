/**
 * Direct-message fixtures (WPMediaVerse messaging) for journeys that start from an
 * existing conversation. Seeding goes through MediaVerse's own MessagingService, so the
 * rows are the ones a real send writes; only the thread's status and age are set
 * directly, to give a spec a deterministic, already-accepted inbox order.
 */
import { dbExec, tablePrefix, wp } from './wp';

/** Whether direct messaging is available (MediaVerse active), as the Messages hub decides. */
export async function messagingAvailable(): Promise<boolean> {
    return (await wp(['eval', "echo \\BuddyNext\\Messages\\MessagesData::available() ? '1' : '0';"]).catch(() => '0')).trim() === '1';
}

/**
 * An active 1:1 thread from `from` to `to` holding one message, last active `hoursAgo`
 * hours ago. Returns the conversation id (throws when MediaVerse refuses the pair).
 */
export async function seedDirectConversation(from: number, to: number, text: string, hoursAgo = 0): Promise<number> {
    const out = await wp([
        'eval',
        `$s = new \\WPMediaVerse\\Messaging\\MessagingService(); $r = $s->find_or_create_conversation( ${from}, ${to} ); $id = (int) $r['conversation_id'];` +
            ` if ( $id ) { $s->send_message( $id, ${from}, array( 'content' => ${JSON.stringify(text)} ) ); global $wpdb;` +
            ` $wpdb->update( $wpdb->prefix . 'mvs_conversation_participants', array( 'status' => 'active' ), array( 'conversation_id' => $id ) );` +
            ` $wpdb->update( $wpdb->prefix . 'mvs_conversations', array( 'last_activity_at' => gmdate( 'Y-m-d H:i:s', time() - ${hoursAgo} * HOUR_IN_SECONDS ) ), array( 'id' => $id ) ); }` +
            ` echo $id;`,
    ]);
    const id = parseInt(out.trim().split(/\s+/).pop() ?? '0', 10);
    if (!(id > 0)) {
        throw new Error(`seedDirectConversation(${from} -> ${to}) failed: ${out.slice(0, 200)}`);
    }
    return id;
}

/** Remove seeded conversations with their messages, reactions and participants. Never throws. */
export async function deleteConversations(ids: number[]): Promise<void> {
    if (!ids.length) {
        return;
    }
    const p = await tablePrefix();
    const list = ids.map(Number).join(',');
    await dbExec(
        `DELETE r FROM ${p}mvs_message_reactions r JOIN ${p}mvs_messages m ON m.id = r.message_id WHERE m.conversation_id IN (${list});` +
            ` DELETE FROM ${p}mvs_messages WHERE conversation_id IN (${list});` +
            ` DELETE FROM ${p}mvs_conversation_participants WHERE conversation_id IN (${list});` +
            ` DELETE FROM ${p}mvs_conversations WHERE id IN (${list});`
    ).catch(() => undefined);
}
