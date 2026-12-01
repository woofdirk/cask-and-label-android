package be.webweaver.apps.caskandlabel.ui

import android.app.Application
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.viewModelScope
import be.webweaver.apps.caskandlabel.data.ApiException
import be.webweaver.apps.caskandlabel.data.Connectivity
import be.webweaver.apps.caskandlabel.data.GroupSummary
import be.webweaver.apps.caskandlabel.data.ProfileRow
import be.webweaver.apps.caskandlabel.data.Repository
import be.webweaver.apps.caskandlabel.data.TastingRow
import kotlinx.coroutines.flow.MutableStateFlow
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

/** Session, profile, groups and visible tastings, shared by all screens; everything comes from the server. */
class AppViewModel(app: Application) : AndroidViewModel(app) {
    private val _state = MutableStateFlow<AppState>(AppState.Loading)
    val state: StateFlow<AppState> = _state.asStateFlow()

    val online: StateFlow<Boolean> = Connectivity.online(app)
        .stateIn(viewModelScope, SharingStarted.Eagerly, Connectivity.isOnline(app))

    private val _groups = MutableStateFlow<List<GroupSummary>>(emptyList())
    val groups: StateFlow<List<GroupSummary>> = _groups.asStateFlow()

    private val _tastings = MutableStateFlow<List<TastingRow>>(emptyList())
    val tastings: StateFlow<List<TastingRow>> = _tastings.asStateFlow()

    private val _loading = MutableStateFlow(false)
    val loading: StateFlow<Boolean> = _loading.asStateFlow()

    private val _error = MutableStateFlow<String?>(null)
    val error: StateFlow<String?> = _error.asStateFlow()

    /** Code from a scanned invite QR or a `caskandlabel://join/<code>` link, shown in the join dialog. */
    val pendingJoinCode = MutableStateFlow<String?>(null)

    init {
        Repository.init(app)
        viewModelScope.launch {
            Repository.signedIn.collect { signedIn ->
                if (signedIn) {
                    loadProfile()
                } else {
                    _groups.value = emptyList()
                    _tastings.value = emptyList()
                    _state.value = AppState.SignedOut
                }
            }
        }
    }

    private suspend fun loadProfile() {
        try {
            val me = Repository.me()
            val profile = me.profile
            _state.value = when {
                !me.user.verified -> AppState.NeedsVerification
                profile == null -> AppState.NeedsProfile
                else -> AppState.Ready(profile)
            }
            _error.value = null
            if (_state.value is AppState.Ready) refresh()
        } catch (e: Exception) {
            if (e is ApiException && e.status == 401) return // signed out: signedIn takes care of it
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

    fun refresh() {
        viewModelScope.launch {
            _loading.value = true
            try {
                val groups = Repository.groups()
                _groups.value = groups
                _tastings.value = Repository.visibleTastings(groups)
                _error.value = null
            } catch (e: Exception) {
                _error.value = errorMessage(getApplication(), e)
            } finally {
                _loading.value = false
            }
        }
    }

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

    fun groupName(id: String?): String? = id?.let { gid -> _groups.value.firstOrNull { it.id == gid }?.name }
}
