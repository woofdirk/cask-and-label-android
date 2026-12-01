package be.webweaver.apps.caskandlabel.ui

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.AlertDialog
import androidx.compose.material3.Button
import androidx.compose.material3.HorizontalDivider
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.OutlinedButton
import androidx.compose.material3.OutlinedTextField
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import be.webweaver.apps.caskandlabel.BuildConfig
import be.webweaver.apps.caskandlabel.R
import be.webweaver.apps.caskandlabel.core.SyncQueue
import be.webweaver.apps.caskandlabel.core.SyncQueue.Kind
import be.webweaver.apps.caskandlabel.data.Repository
import be.webweaver.apps.caskandlabel.data.Sync
import androidx.compose.foundation.layout.Row
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.pluralStringResource

@Composable
fun SettingsScreen(vm: AppViewModel) {
    val state by vm.state.collectAsStateWithLifecycle()
    val profile = (state as? AppState.Ready)?.profile
    var renaming by rememberSaveable { mutableStateOf(false) }
    var newName by rememberSaveable { mutableStateOf("") }
    var error by rememberSaveable { mutableStateOf<String?>(null) }
    var confirmSignOut by rememberSaveable { mutableStateOf(false) }
    var toDrop by androidx.compose.runtime.remember { mutableStateOf<SyncQueue.Item?>(null) }
    val queue by vm.queue.collectAsStateWithLifecycle()
    val syncing by Sync.running.collectAsStateWithLifecycle()
    val online by vm.online.collectAsStateWithLifecycle()

    Column(
        Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(16.dp),
        verticalArrangement = Arrangement.spacedBy(12.dp),
    ) {
        Text(stringResource(R.string.tab_settings), style = MaterialTheme.typography.headlineMedium)
        Text(stringResource(R.string.account), style = MaterialTheme.typography.titleMedium)
        Text(stringResource(R.string.signed_in_as, Repository.currentEmail.orEmpty()))
        Text(stringResource(R.string.display_name_value, profile?.displayName.orEmpty()))
        Text(stringResource(R.string.display_name_footer), style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant)
        // Online only (docs/spec/03-sync.md §1.5), like the group actions.
        OutlinedButton(enabled = online, onClick = { newName = profile?.displayName.orEmpty(); renaming = true }) {
            Text(stringResource(R.string.change_name))
        }
        Button(onClick = { confirmSignOut = true }, modifier = Modifier.fillMaxWidth()) { Text(stringResource(R.string.sign_out)) }
        ErrorText(error)
        HorizontalDivider()
        DataSection(queue, online && !syncing, onSend = vm::refresh, onRetry = vm::retry, onDrop = { toDrop = it })
        HorizontalDivider()
        Text(stringResource(R.string.about), style = MaterialTheme.typography.titleMedium)
        Text(stringResource(R.string.about_text))
        Text(stringResource(R.string.version, BuildConfig.VERSION_NAME), style = MaterialTheme.typography.bodySmall)
        Text(stringResource(R.string.drink_responsibly), style = MaterialTheme.typography.bodySmall)
    }

    if (renaming) {
        AlertDialog(
            onDismissRequest = { renaming = false },
            title = { Text(stringResource(R.string.change_name)) },
            text = {
                OutlinedTextField(newName, { if (it.length <= 40) newName = it }, singleLine = true,
                    label = { Text(stringResource(R.string.your_name)) }, modifier = Modifier.fillMaxWidth())
            },
            confirmButton = {
                TextButton(enabled = newName.isNotBlank(), onClick = {
                    renaming = false
                    vm.rename(newName.trim()) { error = it }
                }) { Text(stringResource(R.string.save)) }
            },
            dismissButton = { TextButton(onClick = { renaming = false }) { Text(stringResource(R.string.cancel)) } },
        )
    }
    if (confirmSignOut) {
        AlertDialog(
            onDismissRequest = { confirmSignOut = false },
            title = { Text(stringResource(R.string.sign_out_confirm)) },
            text = queue.pending.size.takeIf { it > 0 }?.let { n -> { Text(pluralStringResource(R.plurals.sign_out_waiting, n, n)) } },
            confirmButton = { TextButton(onClick = { confirmSignOut = false; vm.signOut() }) { Text(stringResource(R.string.sign_out)) } },
            dismissButton = { TextButton(onClick = { confirmSignOut = false }) { Text(stringResource(R.string.cancel)) } },
        )
    }

    toDrop?.let { item ->
        AlertDialog(
            onDismissRequest = { toDrop = null },
            title = { Text(stringResource(R.string.data_drop_confirm)) },
            confirmButton = { TextButton(onClick = { toDrop = null; vm.drop(item) }) { Text(stringResource(R.string.data_drop)) } },
            dismissButton = { TextButton(onClick = { toDrop = null }) { Text(stringResource(R.string.cancel)) } },
        )
    }
}

/**
 * Settings → Gegevens (docs/spec/03-sync.md §3): how many changes still wait, and the ones the server refused, each
 * with "Opnieuw proberen" and "Laten vallen" (dropping stops the sending only; the phone keeps its copy).
 */
@Composable
private fun DataSection(
    queue: SyncQueue,
    canSend: Boolean,
    onSend: () -> Unit,
    onRetry: (SyncQueue.Item) -> Unit,
    onDrop: (SyncQueue.Item) -> Unit,
) {
    val context = LocalContext.current
    Text(stringResource(R.string.data_title), style = MaterialTheme.typography.titleMedium)
    val waiting = queue.pending.size
    if (waiting == 0) Text(stringResource(R.string.data_all_sent))
    else {
        Text(pluralStringResource(R.plurals.data_waiting, waiting, waiting))
        OutlinedButton(enabled = canSend, onClick = onSend) { Text(stringResource(R.string.data_send_now)) }
    }
    if (queue.rejected.isNotEmpty()) {
        Text(stringResource(R.string.data_refused), style = MaterialTheme.typography.titleSmall)
        Text(stringResource(R.string.data_refused_footer), style = MaterialTheme.typography.bodySmall,
            color = MaterialTheme.colorScheme.onSurfaceVariant)
        for (rejection in queue.rejected) {
            Column {
                Text(describe(context, rejection.item))
                Text(rejection.reason, style = MaterialTheme.typography.bodySmall, color = MaterialTheme.colorScheme.error)
                Row {
                    TextButton(onClick = { onRetry(rejection.item) }) { Text(stringResource(R.string.data_retry)) }
                    TextButton(onClick = { onDrop(rejection.item) }) { Text(stringResource(R.string.data_drop)) }
                }
            }
        }
    }
}

private fun describe(context: android.content.Context, item: SyncQueue.Item): String {
    val data = Repository.store.value?.data?.value
    fun bottleName(id: String?) = data?.bottles?.get(id)?.let { bottleTitle(context, it) } ?: "…"
    return when (item.kind) {
        Kind.bottle -> context.getString(R.string.data_item_bottle, bottleName(item.id))
        Kind.tasting -> context.getString(R.string.data_item_tasting, bottleName(data?.tastings?.get(item.id)?.bottleId))
        Kind.deleteTasting -> context.getString(R.string.data_item_delete_tasting)
        Kind.deleteBottle -> context.getString(R.string.data_item_delete_bottle)
        Kind.leaveBottle -> context.getString(R.string.data_item_leave_bottle)
    }
}
