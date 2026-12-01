package be.webweaver.apps.caskandlabel.data

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

// The JSON of the Cask & Label API (docs/spec/02-api.md): camelCase names, ISO 8601 times with milliseconds, UUIDs.
// Vocabulary values (kind, cask types, flavour profile) use the exact strings of `core.Vocabulary`.

@Serializable
data class User(
    val id: String,
    val email: String? = null,
    val verified: Boolean = false,
    val providers: List<String> = emptyList(),
)

/** The name group mates see, and when you confirmed being 18+. */
@Serializable
data class ProfileRow(
    val displayName: String,
    val adultConfirmedAt: String? = null,
)

/** `GET /me`. */
@Serializable
data class Me(
    val user: User,
    val profile: ProfileRow? = null,
    val premium: JsonObject? = null,
)

/** Sign-up and sign-in answer with a session. */
@Serializable
data class SessionAnswer(val user: User, val token: String, val expiresAt: String? = null)

@Serializable
data class GroupMember(
    val userId: String,
    val displayName: String? = null,
    val role: String = "member",
    val joinedAt: String? = null,
)

@Serializable
data class GroupSummary(
    val id: String,
    val name: String,
    val myRole: String? = null,
    val members: List<GroupMember> = emptyList(),
    val tastingStartedAt: String? = null,
    val tastingEndedAt: String? = null,
    val isFreeGroup: Boolean = false,
    val etag: String? = null,
) {
    fun isAdmin(@Suppress("UNUSED_PARAMETER") userId: String?): Boolean = myRole == "admin"
}

@Serializable
data class Invite(val id: String, val code: String, val createdAt: String? = null, val expiresAt: String? = null)

/** A photo's manifest entry with its signed link (valid an hour; null until the file is uploaded). */
@Serializable
data class PhotoLink(val sha256: String, val url: String? = null, val urlExpiresAt: String? = null)

@Serializable
data class Person(val userId: String, val displayName: String? = null)

@Serializable
data class Holder(val userId: String, val displayName: String? = null, val addedBy: String? = null)

@Serializable
data class BottlePhoto(
    val id: String,
    val kind: String,
    val text: String? = null,
    val sha256: String,
    val url: String? = null,
)

@Serializable
data class Bottle(
    val id: String,
    val name: String,
    val brand: String? = null,
    val distillery: String? = null,
    val kind: String? = null,
    val country: String? = null,
    val region: String? = null,
    val ageYears: Int? = null,
    val vintage: Int? = null,
    val abv: Double? = null,
    val volumeCl: Double? = null,
    val caskTypes: List<String> = emptyList(),
    val caskDetails: List<String> = emptyList(),
    val features: List<String> = emptyList(),
    val peated: Boolean? = null,
    val flavorProfile: String? = null,
    val flavorWords: List<String> = emptyList(),
    val description: String? = null,
    val barcode: String? = null,
    val labelText: String? = null,
    val place: String? = null,
    val founded: Int? = null,
    val owner: String? = null,
    val website: String? = null,
    val articleUrl: String? = null,
    val sources: List<String> = emptyList(),
    val status: String = "pending",
    val visibility: String = "groups",
    val createdBy: Person? = null,
    val holders: List<Holder> = emptyList(),
    val labelPhoto: PhotoLink? = null,
    val photos: List<BottlePhoto> = emptyList(),
    val editedAt: String? = null,
)

/** A tasting as the API returns it; in a group snapshot it also carries the taster's name and the bottle's. */
@Serializable
data class Tasting(
    val id: String,
    val bottleId: String,
    val userId: String,
    val groupId: String? = null,
    val scoreHalfSteps: Int,
    val nose: String? = null,
    val palate: String? = null,
    val finish: String? = null,
    val flavorWords: List<String> = emptyList(),
    val pricePaidEur: Double? = null,
    val tastedAt: String,
    val displayName: String? = null,
    val editedAt: String? = null,
)

/** `GET /groups/{id}/snapshot` (docs/spec/03-sync.md §5). */
@Serializable
data class Snapshot(val group: GroupSummary, val tastings: List<Tasting> = emptyList(), val bottles: List<Bottle> = emptyList())

/** A tasting as the screens show it: with its bottle, the taster's name and the group's name. */
data class TastingRow(
    val id: String,
    val bottleId: String,
    val userId: String,
    val groupId: String?,
    val scoreHalfSteps: Int,
    val nose: String?,
    val palate: String?,
    val finish: String?,
    val flavorWords: List<String>,
    val pricePaidEur: Double?,
    val tastedAt: String,
    val bottle: Bottle?,
    val displayName: String?,
    val groupName: String?,
    /** The label photo for the image loader: the file kept on the phone, else its signed link. */
    val labelPhoto: String?,
)

/** A new tasting as the form makes it; `groupId` null means private. The server sets the owner itself. */
data class NewTasting(
    val id: String,
    val bottleId: String,
    val userId: String,
    val groupId: String?,
    val scoreHalfSteps: Int,
    val nose: String,
    val palate: String,
    val finish: String,
    val flavorWords: List<String>,
    val pricePaidEur: Double?,
    val tastedAt: String,
)

// Request bodies.

@Serializable
data class TastingPut(
    val bottleId: String,
    val groupId: String?,
    val scoreHalfSteps: Int,
    val nose: String?,
    val palate: String?,
    val finish: String?,
    val flavorWords: List<String>,
    val pricePaidEur: Double?,
    val tastedAt: String,
    val editedAt: String,
)

@Serializable
data class Sha(val sha256: String)

/** `PUT /bottles/{id}`: the full writable state (docs/spec/02-api.md §5); a field left out would be emptied. */
@Serializable
data class BottlePut(
    val name: String,
    val brand: String?,
    val distillery: String?,
    val kind: String?,
    val country: String?,
    val region: String?,
    val ageYears: Int?,
    val vintage: Int?,
    val abv: Double?,
    val volumeCl: Double?,
    val caskTypes: List<String>,
    val caskDetails: List<String>,
    val features: List<String>,
    val peated: Boolean?,
    val flavorProfile: String?,
    val flavorWords: List<String>,
    val description: String?,
    val barcode: String?,
    val labelText: String?,
    val place: String?,
    val founded: Int?,
    val owner: String?,
    val website: String?,
    val articleUrl: String?,
    val sources: List<String>,
    val visibility: String,
    val holders: List<String>,
    val labelPhoto: Sha?,
    val photos: List<PhotoPut>,
    val editedAt: String,
)

@Serializable
data class PhotoPut(val id: String, val kind: String, val text: String?, val sha256: String)

/** The answer of `PUT /bottles/{id}`: what to upload next ("label", photo ids). */
@Serializable
data class BottlePutAnswer(
    val bottle: Bottle,
    val upload: List<String> = emptyList(),
    val ignored: List<String> = emptyList(),
    val stale: Boolean = false,
)

/** The answer of `PUT /tastings/{id}`; `stale` = the server has a newer edit (its row comes back). */
@Serializable
data class TastingPutAnswer(val tasting: Tasting, val stale: Boolean = false)
