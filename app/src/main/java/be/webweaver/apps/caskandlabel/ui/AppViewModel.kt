package be.webweaver.apps.caskandlabel.ui

import android.app.Application
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import be.webweaver.apps.caskandlabel.data.ApiException
import be.webweaver.apps.caskandlabel.data.Connectivity
import be.webweaver.apps.caskandlabel.data.GroupSummary
import be.webweaver.apps.caskandlabel.data.ProfileRow
import be.webweaver.apps.caskandlabel.core.SyncQueue
import be.webweaver.apps.caskandlabel.data.Repository
import be.webweaver.apps.caskandlabel.data.Sync
import be.webweaver.apps.caskandlabel.data.TastingRow
import kotlinx.coroutines.ExperimentalCoroutinesApi
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.flatMapLatest
import kotlinx.coroutines.flow.flowOf
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch

/** Where the app stands: which screen the root shows. */
sealed interface AppState {
    data object Loading : AppState
    data object SignedOut : AppState

    /** An e-mail account whose address isn't confirmed yet: the server refuses data until the mailed code is in. */
    data object NeedsVerification : AppState
    data object NeedsProfile : AppState
    data class Ready(val profile: ProfileRow) : AppState
}

/**
 * Session, profile, groups and visible tastings, shared by all screens. Everything shown comes from the phone's
 * working copy; a sync round (docs/spec/03-sync.md) sends my changes and brings down what changed.
 */
@OptIn(ExperimentalCoroutinesApi::class)
class AppViewModel(app: Application) : AndroidViewModel(app) {
    private val _state = MutableStateFlow<AppState>(AppState.Loading)
    val state: StateFlow<AppState> = _state.asStateFlow()

    val online: StateFlow<Boolean> = Connectivity.online(app)
        .stateIn(viewModelScope, SharingStarted.Eagerly, Connectivity.isOnline(app))

    init {
        Repository.init(app)
    }

    val groups: StateFlow<List<GroupSummary>> = Repository.groups.stateIn(viewModelScope, SharingStarted.Eagerly, emptyList())

    val tastings: StateFlow<List<TastingRow>> = Repository.tastings.stateIn(viewModelScope, SharingStarted.Eagerly, emptyList())

    /** What still waits to go up, and what the server refused (Settings → Gegevens). */
    val queue: StateFlow<SyncQueue> = Repository.store
        .flatMapLatest { s -> s?.data?.map { it.queue } ?: flowOf(SyncQueue()) }
        .stateIn(viewModelScope, SharingStarted.Eagerly, SyncQueue())

    private val _loading = MutableStateFlow(false)
    val loading: StateFlow<Boolean> = _loading.asStateFlow()

    private val _error = MutableStateFlow<String?>(null)
    val error: StateFlow<String?> = _error.asStateFlow()

    /** Code from a scanned invite QR or a `caskandlabel://join/<code>` link, shown in the join dialog. */
    val pendingJoinCode = MutableStateFlow<String?>(null)

    init {
        viewModelScope.launch {
            Repository.signedIn.collect { signedIn ->
                if (signedIn) loadProfile() else _state.value = AppState.SignedOut
            }
        }
        // The network is back: send what waits and fetch what changed.
        viewModelScope.launch {
            online.drop(1).filter { it }.collect { if (_state.value is AppState.Ready) refresh() }
        }
    }

    private fun stateOf(me: be.webweaver.apps.caskandlabel.data.Me): AppState {
        val profile = me.profile
        return when {
            !me.user.verified -> AppState.NeedsVerification
            profile == null -> AppState.NeedsProfile
            else -> AppState.Ready(profile)
        }
    }

    private suspend fun loadProfile() {
        // Offline-first: open with what the phone kept, then ask the server.
        Repository.cachedMe()?.let { cached ->
            if (_state.value == AppState.Loading || _state.value == AppState.SignedOut) {
                _state.value = stateOf(cached)
                if (_state.value is AppState.Ready) refresh()
            }
        }
        try {
            val wasReady = _state.value is AppState.Ready
            _state.value = stateOf(Repository.me())
            _error.value = null
            if (_state.value is AppState.Ready && !wasReady) refresh()
        } catch (e: Exception) {
            if (e is ApiException && e.status == 401) return // signed out: signedIn takes care of it
            if (e is java.io.IOException && _state.value is AppState.Ready) return // offline: the kept copy is shown
            _error.value = errorMessage(getApplication(), e)
            if (_state.value == AppState.Loading) _state.value = AppState.NeedsProfile
        }
    }

    fun retryProfile() { viewModelScope.launch { loadProfile() } }

    /** Sign in, or make the account (then the mailed code is asked). */
    fun signIn(email: String, password: String, newAccount: Boolean, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                if (newAccount) Repository.signUp(email, password) else Repository.signIn(email, password)
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    fun verify(code: String, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                Repository.verify(code)
                loadProfile()
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    fun resendCode(onDone: () -> Unit, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                Repository.resendCode()
                onDone()
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    fun createProfile(name: String, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                Repository.createProfile(name)
                loadProfile()
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    fun rename(name: String, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                Repository.renameProfile(name)
                loadProfile()
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    /** A sync round: up, then down. A failure keeps what the phone has and says so. */
    fun refresh() {
        viewModelScope.launch {
            _loading.value = true
            try {
                val failure = Sync.round(pull = true).failure
                _error.value = when {
                    failure == null -> null
                    failure is ApiException && failure.status == 401 -> null
                    failure is java.io.IOException -> getApplication<Application>().getString(be.webweaver.apps.caskandlabel.R.string.sync_offline)
                    else -> errorMessage(getApplication(), failure)
                }
            } finally {
                _loading.value = false
            }
        }
    }

    /** The app comes to the front (docs/spec/03-sync.md §3: a round then). */
    fun onForeground() {
        if (_state.value is AppState.Ready) refresh()
    }

    fun retry(item: SyncQueue.Item) { viewModelScope.launch { Repository.retry(item) } }

    fun drop(item: SyncQueue.Item) { viewModelScope.launch { Repository.drop(item) } }

    /** Runs a server action, refreshes on success, and reports a readable error otherwise. */
    fun run(action: suspend () -> Unit, onDone: () -> Unit = {}, onError: (String) -> Unit) {
        viewModelScope.launch {
            try {
                action()
                refresh()
                onDone()
            } catch (e: Exception) {
                onError(errorMessage(getApplication(), e))
            }
        }
    }

    fun signOut() { viewModelScope.launch { Repository.signOut() } }

    fun groupName(id: String?): String? = id?.let { gid -> groups.value.firstOrNull { it.id == gid }?.name }
}
