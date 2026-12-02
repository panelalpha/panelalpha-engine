# Completes Dradis CE's first-run setup (shared password, usage sharing, kit)
# from ~/.panelalpha/app-credentials.env, with the same model calls as the
# setup controllers (app/controllers/setup/*). Runs under `bin/rails runner` in
# the one-shot `seed` service, which has no published port. Each step runs only
# while it is still pending, so a password changed in the app is kept.
password = ENV['DRADIS_PASSWORD'].to_s
abort 'dradis seed: DRADIS_PASSWORD missing' if password.empty?

# Setup::PasswordsController#create: the shared password everyone signs in with.
if Configuration.shared_password == 'improvable_dradis'
  setting = Configuration.find_by_name('admin:password')
  setting.value = BCrypt::Password.create(password)
  setting.save!
  puts 'dradis seed: shared password set'
end

# Setup::AnalyticsController#create: usage sharing off.
if Configuration.where(name: 'admin:usage_sharing').empty?
  Configuration.create!(name: 'admin:usage_sharing', value: 0)
  puts 'dradis seed: usage sharing off'
end

# Setup::KitsController#create with kit "none": default tags, then the issue
# library node, which marks the setup done.
if Node.count.zero?
  Tag::DEFAULT_TAGS.each { |name| Tag.find_or_create_by!(name: name) }
  Project.new.issue_library
  puts 'dradis seed: setup finished (no kit)'
end

pending = Configuration.shared_password == 'improvable_dradis' ||
  Configuration.where(name: 'admin:usage_sharing').empty? || Node.count.zero?
abort 'dradis seed: the setup is still open' if pending

works = BCrypt::Password.new(Configuration.shared_password) == password
puts "dradis seed: the generated password #{works ? 'signs in' : 'was changed in the app since'}"
