package be.webweaver.apps.caskandlabel.data

import android.app.job.JobInfo
import android.app.job.JobParameters
import android.app.job.JobScheduler
import android.app.job.JobService
import android.content.ComponentName
import android.content.Context
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch

/**
 * Sends what still waits in the background (docs/spec/03-sync.md §3, like WoofPilot's `OutboxRetryJob`): runs when
 * a network is up, and again with growing pauses while the server can't be reached. Survives a restart of the phone.
 */
class SyncJob : JobService() {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.IO)

    override fun onStartJob(params: JobParameters): Boolean {
        Repository.init(applicationContext)
        scope.launch {
            val result = runCatching { Sync.round(pull = false, fromJob = true) }.getOrNull()
            // Still waiting because the round stopped (no server, signed in again later): try again after the backoff.
            jobFinished(params, result != null && result.stillWaiting && result.failure != null && Repository.hasSession)
        }
        return true
    }

    override fun onStopJob(params: JobParameters): Boolean = true

    override fun onDestroy() {
        scope.cancel()
        super.onDestroy()
    }

    companion object {
        private const val ID = 4201

        fun schedule(context: Context) {
            val scheduler = context.getSystemService(JobScheduler::class.java) ?: return
            // Already planned: keep it (scheduling again would restart its backoff, or stop it while it runs).
            if (scheduler.getPendingJob(ID) != null) return
            scheduler.schedule(
                JobInfo.Builder(ID, ComponentName(context, SyncJob::class.java))
                    .setRequiredNetworkType(JobInfo.NETWORK_TYPE_ANY)
                    .setBackoffCriteria(30_000, JobInfo.BACKOFF_POLICY_EXPONENTIAL)
                    .setPersisted(true)
                    .build()
            )
        }
    }
}
