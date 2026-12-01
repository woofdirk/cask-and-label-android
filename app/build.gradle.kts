import java.util.Properties

plugins {
    alias(libs.plugins.android.application)
    alias(libs.plugins.kotlin.compose)
    alias(libs.plugins.kotlin.serialization)
}

// The Cask & Label API (docs/spec/02-api.md): debug builds talk to the test copy, release builds to production.
// local.properties (git ignores it) may point debug builds elsewhere, e.g. the Docker server on this machine:
//   api.baseUrl=http://localhost:8091/v1/      (with: adb reverse tcp:8091 tcp:8091)
val localProperties = Properties().apply {
    val file = rootProject.file("local.properties")
    if (file.exists()) file.inputStream().use { load(it) }
}
val testApi = "https://cask-and-label-api-test.webweaver.be/v1/"
val productionApi = "https://cask-and-label-api.webweaver.be/v1/"
// or, for one build:  ./gradlew installDebug -Papi.baseUrl=http://localhost:8091/v1/
val debugApi = (project.findProperty("api.baseUrl") as String?) ?: localProperties.getProperty("api.baseUrl") ?: testApi

android {
    namespace = "be.webweaver.apps.caskandlabel"
    compileSdk {
        version = release(37)
    }

    defaultConfig {
        applicationId = "be.webweaver.apps.caskandlabel"
        minSdk = 26
        targetSdk = 37
        versionCode = 1
        versionName = "0.1"
    }

    buildTypes {
        debug {
            buildConfigField("String", "API_BASE_URL", "\"$debugApi\"")
        }
        release {
            buildConfigField("String", "API_BASE_URL", "\"$productionApi\"")
            optimization {
                enable = false
            }
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    buildFeatures {
        compose = true
        buildConfig = true
    }
}

dependencies {
    implementation(libs.androidx.core.ktx)
    implementation(libs.androidx.activity.compose)
    implementation(libs.androidx.lifecycle.viewmodel.compose)
    implementation(libs.androidx.lifecycle.runtime.compose)
    implementation(libs.androidx.navigation.compose)
    implementation(libs.androidx.exifinterface)
    implementation(platform(libs.compose.bom))
    implementation(libs.compose.ui)
    implementation(libs.compose.ui.tooling.preview)
    implementation(libs.compose.material3)
    implementation(libs.compose.material.icons)
    debugImplementation(libs.compose.ui.tooling)
    implementation(libs.okhttp)
    implementation(libs.kotlinx.serialization.json)
    implementation(libs.coil.compose)
    implementation(libs.coil.network.okhttp)
    implementation(libs.zxing.core)
    implementation(libs.zxing.android.embedded)
    testImplementation(libs.junit)
    testImplementation(libs.okhttp.mockwebserver)
}
