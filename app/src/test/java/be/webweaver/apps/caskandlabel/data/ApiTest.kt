package be.webweaver.apps.caskandlabel.data

import kotlinx.coroutines.runBlocking
import kotlinx.serialization.builtins.ListSerializer
import kotlinx.serialization.json.jsonObject
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assert.fail
import org.junit.Before
import org.junit.Test

/** The HTTP layer against a local mock server: headers, errors, sign-out on an ended session, ETags, photo hashes. */
class ApiTest {
    private lateinit var server: MockWebServer
    private var token: String? = "session-token"
    private var signedOut = false
    private lateinit var api: Api

    @Before
    fun setUp() {
        server = MockWebServer()
        server.start()
        api = Api(tokens = { token }, onSignedOut = { signedOut = true }, baseUrl = server.url("/v1/").toString())
    }

    @After
    fun tearDown() {
        server.close()
    }

    private fun answer(code: Int, body: String = "", vararg headers: Pair<String, String>) {
        val builder = MockResponse.Builder().code(code).body(body)
        headers.forEach { (k, v) -> builder.addHeader(k, v) }
        server.enqueue(builder.build())
    }

    @Test
    fun everyCallCarriesTokenLanguageAndClient() = runBlocking {
        answer(200, """{"items":[]}""")
        api.get("groups", mapOf("q" to "Caol Ila & 12", "cursor" to null))

        val request = server.takeRequest()
        assertEquals("/v1/groups?q=Caol+Ila+%26+12", request.target)
        assertEquals("Bearer session-token", request.headers["Authorization"])
        assertTrue(request.headers["X-Client"]!!.startsWith("android/"))
        assertTrue(request.headers["Accept-Language"]!!.isNotEmpty())
    }

    @Test
    fun noTokenNoAuthorization() = runBlocking {
        token = null
        answer(200, "{}")
        api.get("releases/android")

        assertNull(server.takeRequest().headers["Authorization"])
    }

    @Test
    fun errorsBecomeApiExceptionsWithTheServersText() = runBlocking {
        answer(422, """{"error":"invalid_field","message":"Niet alle velden zijn juist ingevuld.","fields":{"name":"Te lang."}}""")
        try {
            api.send("POST", "groups", """{"name":""}""")
            fail("no exception")
        } catch (e: ApiException) {
            assertEquals(422, e.status)
            assertEquals("invalid_field", e.code)
            assertEquals("Niet alle velden zijn juist ingevuld.", e.message)
            assertEquals(mapOf("name" to "Te lang."), e.fields)
        }
        assertFalse(signedOut)
    }

    @Test
    fun anEndedSessionSignsOut() = runBlocking {
        answer(401, """{"error":"invalid_token","message":"Je bent afgemeld."}""")
        runCatching { api.get("me") }

        assertTrue(signedOut)
    }

    @Test
    fun aWrongPasswordDoesNotSignOut() = runBlocking {
        answer(401, """{"error":"invalid_credentials","message":"Onjuist e-mailadres of wachtwoord."}""")
        val error = runCatching { api.send("POST", "auth/login", "{}") }.exceptionOrNull() as ApiException

        assertEquals("invalid_credentials", error.code)
        assertFalse(signedOut)
    }

    @Test
    fun notModifiedIsPassedOnWithoutBody() = runBlocking {
        answer(304, "", "ETag" to "\"abc\"")
        val response = api.get("groups/g1/snapshot", ifNoneMatch = "\"abc\"")

        assertEquals(304, response.status)
        assertEquals("\"abc\"", server.takeRequest().headers["If-None-Match"])
    }

    @Test
    fun photosAnnounceTheirHash() = runBlocking {
        answer(204)
        val jpeg = byteArrayOf(0xFF.toByte(), 0xD8.toByte(), 1, 2, 3)
        api.putJpeg("bottles/b1/label/file", jpeg)

        val request = server.takeRequest()
        assertEquals("PUT", request.method)
        assertEquals("image/jpeg", request.headers["Content-Type"])
        assertEquals(Api.sha256(jpeg), request.headers["X-Content-SHA256"])
        assertEquals(64, Api.sha256(jpeg).length)
    }

    @Test
    fun aPostWithoutBodySendsAnEmptyObject() = runBlocking {
        answer(201, """{"invite":{"id":"i1","code":"K7MQ2X"}}""")
        api.send("POST", "groups/g1/invites")

        assertEquals("{}", server.takeRequest().body!!.utf8())
    }

    /** The JSON shapes of docs/spec/02-api.md decode into the models (unknown fields are ignored). */
    @Test
    fun theApisJsonDecodes() {
        val json = api.json
        val group = json.decodeFromString(GroupSummary.serializer(), """
            {"id":"g1","name":"Whisky vrienden","createdAt":"2026-11-30T12:00:00.000Z","myRole":"admin",
             "members":[{"userId":"u1","displayName":"Erik","role":"admin","joinedAt":"2026-11-30T12:00:00.000Z"}],
             "tastingStartedAt":null,"tastingEndedAt":null,"isFreeGroup":true,"etag":"\"e\""}""")
        assertTrue(group.isAdmin("u1"))
        assertEquals("Erik", group.members.single().displayName)

        val snapshot = json.decodeFromString(Snapshot.serializer(), """
            {"group":{"id":"g1","name":"A"},
             "tastings":[{"id":"t1","bottleId":"b1","userId":"u2","groupId":"g1","scoreHalfSteps":15,"nose":null,
                          "flavorWords":["vanille"],"pricePaidEur":54.95,"tastedAt":"2026-11-29T20:00:00.000Z",
                          "createdAt":"…","updatedAt":"…","editedAt":"…","displayName":"Bob",
                          "bottle":{"id":"b1","name":"Lasanta","ageYears":12}}],
             "bottles":[{"id":"b1","name":"Lasanta","ageYears":12,"abv":43,"caskTypes":["Sherry Cask"],
                         "externalIds":{},"createdBy":{"userId":"u1","displayName":"Erik"},
                         "holders":[{"userId":"u2","displayName":"Bob","addedBy":"u1"}],
                         "labelPhoto":{"sha256":"aa","url":"https://x/v1/files/f?exp=1&sig=s","urlExpiresAt":"…"},
                         "photos":[{"id":"p1","kind":"back","text":null,"sha256":"bb","url":null,"urlExpiresAt":null}]}]}""")
        assertEquals("Bob", snapshot.tastings.single().displayName)
        assertEquals(43.0, snapshot.bottles.single().abv)
        assertEquals("https://x/v1/files/f?exp=1&sig=s", snapshot.bottles.single().labelPhoto?.url)

        val me = json.decodeFromString(Me.serializer(), """
            {"user":{"id":"u1","email":"erik@example.com","verified":false,"providers":["password"]},
             "profile":null,"premium":{"status":"free","aiScansLeftToday":30}}""")
        assertFalse(me.user.verified)
        assertNull(me.profile)

        val invites = json.decodeFromJsonElement(ListSerializer(Invite.serializer()),
            json.parseToJsonElement("""{"items":[{"id":"i1","code":"K7MQ2X","createdAt":"…","expiresAt":"…"}]}""").jsonObject["items"]!!)
        assertEquals("K7MQ2X", invites.single().code)
    }
}
