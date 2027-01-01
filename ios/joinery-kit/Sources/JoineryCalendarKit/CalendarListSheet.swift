import SwiftUI
import JoineryKit

/// The member's list of calendars, and the other sources that can put
/// something on theirs, each with a checkbox in its color. What is unchecked
/// is left out of the calendar on every device. Calendars are made, changed
/// and deleted on the web page, which the last row opens.
struct CalendarListSheet: View {
    @ObservedObject var store: CalendarStore
    /// Opens the web calendar; nil where the app has no web session.
    let onOpenWeb: (() -> Void)?

    @Environment(\.dismiss) private var dismiss

    var body: some View {
        NavigationStack {
            List {
                if let error = store.listError {
                    Text(error)
                        .foregroundStyle(.red)
                        .accessibilityIdentifier("cal_list_error")
                }
                ForEach(store.list?.rows ?? []) { row in
                    Button {
                        Task { await store.setHidden(!row.hidden, row.which) }
                    } label: {
                        HStack(spacing: 12) {
                            Image(systemName: row.hidden ? "square" : "checkmark.square.fill")
                                .font(.title3)
                                .foregroundStyle(Color(hex: row.colorHex))
                            Text(row.name)
                            Spacer(minLength: 4)
                            if row.isDefault {
                                Text("Default").font(.caption).foregroundStyle(.secondary)
                            }
                        }
                        .contentShape(Rectangle())
                    }
                    .buttonStyle(.plain)
                    .accessibilityAddTraits(row.hidden ? [] : .isSelected)
                    .accessibilityIdentifier("cal_list_row_\(row.id)")
                }
                if let onOpenWeb {
                    Button("Add or change calendars", action: onOpenWeb)
                        .accessibilityIdentifier("cal_list_web")
                }
            }
            .navigationTitle("Calendars")
            .navigationBarTitleDisplayMode(.inline)
            .toolbar {
                ToolbarItem(placement: .confirmationAction) {
                    Button("Done") { dismiss() }
                        .accessibilityIdentifier("cal_list_done")
                }
            }
            .task { await store.loadList() }
        }
        .presentationDetents([.medium, .large])
    }
}
