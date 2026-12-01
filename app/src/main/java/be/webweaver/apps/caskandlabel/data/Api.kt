package be.webweaver.apps.caskandlabel.data

import be.webweaver.apps.caskandlabel.BuildConfig
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonPrimitive
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import java.security.MessageDigest
import java.util.Locale
import java.util.concurrent.TimeUnit

/**
 * A refusal of the Cask & Label API: `{"error": "<code>", "message": "<text in the asked language>"}`
 * (docs/spec/02-api.md §1, §10). [code] is what the app acts on; [message] is ready to show.
 */
class ApiException(val status: Int, val code: String, message: String, val fields: Map<String, String> = emptyMap()) :
    Exception(message)

/** The answer of a call: its status, body (empty for 204/304) and ETag. */
class ApiResponse(val status: Int, val body: String, val etag: String?)

/**
 * HTTP to the Cask & Label API (`BuildConfig.API_BASE_URL`, the test API in debug builds). Every call carries the
 * session token, the phone's language (error texts come back in it) and `X-Client` (docs/spec/02-api.md §1).
 */
class Api(
    private val tokens: () -> String?,
    private val onSignedOut: () -> Unit,
    baseUrl: String = BuildConfig.API_BASE_URL,
) {
    val json = Json {
        ignoreUnknownKeys = true
        encodeDefaults = true
        explicitNulls = true
    }

    private val http = OkHttpClient.Builder()
        .connectTimeout(15, TimeUnit.SECONDS)
        // The AI label scan may take up to 30 s on the server.
        .readTimeout(40, TimeUnit.SECONDS)
        .writeTimeout(40, TimeUnit.SECONDS)
        .build()

    private val base = baseUrl.trimEnd('/') + "/"
    private val client = "android/${BuildConfig.VERSION_NAME} (${BuildConfig.VERSION_CODE})"
    private val jsonType = "application/json; charset=utf-8".toMediaType()

    suspend fun get(path: String, query: Map<String, String?> = emptyMap(), ifNoneMatch: String? = null): ApiResponse =
        call("GET", path, query, null, ifNoneMatch)

    suspend fun send(method: String, path: String, body: String? = null): ApiResponse =
        call(method, path, emptyMap(), body?.toRequestBody(jsonType) ?: if (method == "GET" || method == "DELETE") null else "{}".toRequestBody(jsonType), null)

    /** A raw JPEG with its SHA-256 announced (`X-Content-SHA256`), for photo files. */
    suspend fun putJpeg(path: String, jpeg: ByteArray): ApiResponse =
        call("PUT", path, emptyMap(), jpeg.toRequestBody("image/jpeg".toMediaType()), null, mapOf("X-Content-SHA256" to sha256(jpeg)))

    /**
     * A photo file through its signed link (`GET /files/{id}?exp=…&sig=…`, docs/spec/02-api.md §7): no token, the
     * signature is the right to read it. Only links of this API are followed.
     */
    suspend fun download(url: String): ByteArray = withContext(Dispatchers.IO) {
        require(url.startsWith(base.substringBefore("/v1/").trimEnd('/') + "/")) { "not an API link" }
        val request = Request.Builder().url(url).header("X-Client", client).build()
        http.newCall(request).execute().use { response ->
            if (!response.isSuccessful) answer(response)
            response.body.bytes()
        }
    }

    private suspend fun call(
        method: String,
        path: String,
        query: Map<String, String?>,
        body: RequestBody?,
        ifNoneMatch: String?,
        extraHeaders: Map<String, String> = emptyMap(),
    ): ApiResponse = withContext(Dispatchers.IO) {
        val url = StringBuilder(base).append(path.trimStart('/'))
        val params = query.filterValues { it != null }
        if (params.isNotEmpty()) {
            url.append('?').append(params.entries.joinToString("&") { (k, v) -> "$k=${java.net.URLEncoder.encode(v, "UTF-8")}" })
        }
        val request = Request.Builder().url(url.toString()).method(method, body)
            .header("Accept", "application/json")
            .header("Accept-Language", Locale.getDefault().toLanguageTag())
            .header("X-Client", client)
            .apply {
                tokens()?.let { header("Authorization", "Bearer $it") }
                ifNoneMatch?.let { header("If-None-Match", it) }
                extraHeaders.forEach { (k, v) -> header(k, v) }
            }
            .build()
        http.newCall(request).execute().use { response -> answer(response) }
    }

    private fun answer(response: Response): ApiResponse {
        val text = response.body.string()
        if (response.isSuccessful || response.code == 304) {
            return ApiResponse(response.code, text, response.header("ETag"))
        }
        val error = runCatching { json.decodeFromString(JsonObject.serializer(), text) }.getOrNull()
        val code = error?.get("error")?.jsonPrimitive?.content ?: "http_${response.code}"
        val message = error?.get("message")?.jsonPrimitive?.content ?: "HTTP ${response.code}"
        val fields = (error?.get("fields") as? JsonObject)?.mapValues { it.value.jsonPrimitive.content }.orEmpty()
        // The session ended (signed out elsewhere, or idle too long): back to the sign-in screen.
        if (response.code == 401 && code == "invalid_token") onSignedOut()
        throw ApiException(response.code, code, message, fields)
    }

    companion object {
        fun sha256(bytes: ByteArray): String =
            MessageDigest.getInstance("SHA-256").digest(bytes).joinToString("") { "%02x".format(it) }
    }
}
