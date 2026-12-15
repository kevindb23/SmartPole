plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "app.signage.player"
    compileSdk = 35

    defaultConfig {
        applicationId = "app.signage.player"
        minSdk = 19
        targetSdk = 34
        versionCode = 11
        versionName = "1.4.5"
        multiDexEnabled = true
        // Server the player talks to unless one is set in the hidden menu. Override: -PserverUrl=https://host
        val server = (project.findProperty("serverUrl") as String?) ?: "http://126.209.31.171"
        buildConfigField("String", "DEFAULT_SERVER_URL", "\"$server\"")
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            signingConfig = signingConfigs.getByName("debug")
        }
    }
    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions { jvmTarget = "17" }
    buildFeatures { buildConfig = true }
    lint { abortOnError = false }
}

dependencies {
    testImplementation("junit:junit:4.13.2")
    // Android 4.4 (API 19): ExoPlayer 2 runs on API 16+, Media3 needs API 21+.
    // androidx.core 1.6.0 is the last release that still supports API 19.
    implementation("androidx.core:core:1.6.0")
    implementation("androidx.multidex:multidex:2.0.1")
    implementation("com.google.android.exoplayer:exoplayer-core:2.19.1")
    implementation("com.google.android.exoplayer:exoplayer-ui:2.19.1")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.10.1")
}
