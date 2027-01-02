package com.getjoinery.android

import android.app.Activity
import android.content.pm.ApplicationInfo
import android.os.Bundle

/**
 * What an instrumented test may say at start (another site, another build
 * number, a module left out). Any app on the phone can start this one, so a
 * released build reads none of it. The flag and not `BuildConfig.DEBUG`: no app
 * here generates one.
 */
fun Activity.testExtras(): Bundle? =
    if (applicationInfo.flags and ApplicationInfo.FLAG_DEBUGGABLE != 0) intent?.extras else null
