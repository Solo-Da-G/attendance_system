plugins {
    id("com.android.application")
    id("org.jetbrains.kotlin.android")
}

android {
    namespace = "com.tdshitech.attendance"
    compileSdk = 34

    defaultConfig {
        applicationId = "com.tdshitech.attendance"
        minSdk = 24
        targetSdk = 34
        versionCode = 20
        versionName = "2.0.0"

        buildConfigField("String", "BASE_URL", "\"https://attendance-system-delta-five.vercel.app\"")
    }

    signingConfigs {
        create("release") {
            val ksPath = System.getenv("TDS_KEYSTORE_PATH")
            val ksPass = System.getenv("TDS_KEYSTORE_PASSWORD")
            val kAlias = System.getenv("TDS_KEY_ALIAS") ?: "tds-attendance-key"
            val kPass  = System.getenv("TDS_KEY_PASSWORD") ?: ksPass
            if (!ksPath.isNullOrBlank() && !ksPass.isNullOrBlank() && file(ksPath).exists()) {
                storeFile = file(ksPath)
                storePassword = ksPass
                keyAlias = kAlias
                keyPassword = kPass
            }
        }
    }

    buildTypes {
        release {
            isMinifyEnabled = false
            isShrinkResources = false
            val relSign = signingConfigs.getByName("release")
            signingConfig = if (relSign.storeFile != null) relSign else signingConfigs.getByName("debug")
        }
        debug {
            isMinifyEnabled = false
        }
    }

    compileOptions {
        sourceCompatibility = JavaVersion.VERSION_17
        targetCompatibility = JavaVersion.VERSION_17
    }
    kotlinOptions {
        jvmTarget = "17"
    }
    buildFeatures {
        buildConfig = true
    }
}

dependencies {
    implementation("com.google.androidbrowserhelper:androidbrowserhelper:2.5.0")
    implementation("androidx.core:core-ktx:1.13.1")
    implementation("androidx.appcompat:appcompat:1.7.0")
    implementation("androidx.work:work-runtime-ktx:2.9.1")
    implementation("org.jetbrains.kotlinx:kotlinx-coroutines-android:1.8.1")
}
