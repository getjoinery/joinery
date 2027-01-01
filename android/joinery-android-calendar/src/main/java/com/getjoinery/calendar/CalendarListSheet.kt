package com.getjoinery.calendar

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.verticalScroll
import androidx.compose.material3.Checkbox
import androidx.compose.material3.CheckboxDefaults
import androidx.compose.material3.ExperimentalMaterial3Api
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.ModalBottomSheet
import androidx.compose.material3.Text
import androidx.compose.material3.TextButton
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp

/** The member's list of calendars, and the other sources that can put
 *  something on theirs, each with a checkbox in its color. What is unchecked is
 *  left out of the calendar on every device. Calendars are made, changed and
 *  deleted on the web page, which the last row opens ([onOpenWeb] null where
 *  the app has no web session). */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
internal fun CalendarListSheet(
    store: CalendarStore,
    onSetHidden: (Boolean, CalListRow.Which) -> Unit,
    onOpenWeb: (() -> Unit)?,
    onDismiss: () -> Unit,
) {
    LaunchedEffect(Unit) { store.loadList() }

    ModalBottomSheet(onDismissRequest = onDismiss, modifier = Modifier.testTag("cal_list_sheet")) {
        Column(
            Modifier
                .fillMaxWidth()
                .verticalScroll(rememberScrollState())
                .padding(horizontal = 16.dp)
                .padding(bottom = 32.dp),
        ) {
            Text(
                "Calendars",
                style = MaterialTheme.typography.titleMedium,
                modifier = Modifier.padding(horizontal = 12.dp).padding(bottom = 8.dp),
            )
            store.listError?.let {
                Text(
                    it,
                    color = MaterialTheme.colorScheme.error,
                    modifier = Modifier.padding(horizontal = 12.dp).testTag("cal_list_error"),
                )
            }
            store.list?.rows?.forEach { row ->
                Row(
                    Modifier
                        .fillMaxWidth()
                        .toggleable(value = !row.hidden, role = Role.Checkbox) { shown -> onSetHidden(!shown, row.which) }
                        .padding(horizontal = 12.dp, vertical = 12.dp)
                        .testTag("cal_list_row_${row.id}"),
                    horizontalArrangement = Arrangement.spacedBy(12.dp),
                    verticalAlignment = Alignment.CenterVertically,
                ) {
                    val color = parseHexColor(row.colorHex)
                    Checkbox(
                        checked = !row.hidden,
                        onCheckedChange = null,   // the whole row is the checkbox
                        colors = CheckboxDefaults.colors(
                            checkedColor = color, uncheckedColor = color, checkmarkColor = Color.White,
                        ),
                    )
                    Text(row.name, maxLines = 1, overflow = TextOverflow.Ellipsis, modifier = Modifier.weight(1f))
                    if (row.isDefault) {
                        Text(
                            "Default",
                            style = MaterialTheme.typography.labelSmall,
                            color = MaterialTheme.colorScheme.onSurfaceVariant,
                        )
                    }
                }
            }
            if (onOpenWeb != null) {
                TextButton(onClick = onOpenWeb, modifier = Modifier.testTag("cal_list_web")) {
                    Text("Add or change calendars")
                }
            }
        }
    }
}
