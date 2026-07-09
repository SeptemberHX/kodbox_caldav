"""Application services for KodBox CalDAV server."""

import asyncio
import logging
from datetime import datetime, timezone, timedelta
from typing import List, Optional, Dict
from threading import RLock

from domain import Project, Task, Calendar, ProjectRepository, CalendarRepository


class DataSyncService:
    """Service for managing data synchronization with KodBox."""
    
    def __init__(
        self, 
        project_repository: ProjectRepository,
        calendar_repository: CalendarRepository,
        sync_interval: int = 300  # 5 minutes
    ):
        self.project_repository = project_repository
        self.calendar_repository = calendar_repository
        self.sync_interval = sync_interval
        self.logger = logging.getLogger(__name__)
        
        # Thread-safe cache
        self._cache_lock = RLock()
        self._projects_cache: Dict[str, Project] = {}
        self._calendars_cache: Dict[str, str] = {}
        self._last_sync: Optional[datetime] = None
        
        # Track task IDs to detect deletions
        self._previous_task_ids: Dict[str, set] = {}  # project_id -> set of task_ids
        
    async def sync_all_data(self) -> None:
        """Synchronize all project and task data."""
        try:
            self.logger.info("Starting data synchronization...")
            
            # Fetch all projects
            projects = await self.project_repository.get_all_projects()
            
            new_projects = {}
            new_calendars = {}
            
            # Process each project (tasks are already included via get_all_projects)
            for project in projects:
                try:
                    # Tasks are already populated by get_all_projects(), no need to fetch separately
                    new_projects[project.id] = project
                    
                    # Generate calendar data
                    calendar_data = await self.calendar_repository.get_calendar_data(project)
                    new_calendars[project.id] = calendar_data
                    
                    self.logger.debug(f"Processed project {project.id} '{project.name}' with {len(project.tasks)} tasks")
                except Exception as e:
                    self.logger.warning(f"Failed to process project {project.id}: {e}")
                    # Still cache the project even if calendar generation failed
                    new_projects[project.id] = project
                    
                    # Generate empty calendar for failed projects
                    try:
                        calendar_data = await self.calendar_repository.get_calendar_data(project)
                        new_calendars[project.id] = calendar_data
                    except Exception as cal_e:
                        self.logger.warning(f"Failed to generate calendar for project {project.id}: {cal_e}")
            
            # Track task deletions
            new_task_ids = {}
            for project in new_projects.values():
                new_task_ids[project.id] = {task.id for task in project.tasks}
            
            # Detect deleted tasks
            deleted_tasks = {}
            for project_id in self._previous_task_ids:
                if project_id in new_task_ids:
                    deleted = self._previous_task_ids[project_id] - new_task_ids[project_id]
                    if deleted:
                        deleted_tasks[project_id] = deleted
                        self.logger.info(f"Detected {len(deleted)} deleted tasks in project {project_id}: {deleted}")
            
            # Update cache atomically
            with self._cache_lock:
                self._projects_cache = new_projects
                self._calendars_cache = new_calendars
                self._previous_task_ids = new_task_ids
                self._last_sync = datetime.now(timezone.utc)
                
            self.logger.info(f"Data sync completed. {len(new_projects)} projects cached.")
            
        except Exception as e:
            self.logger.error(f"Data synchronization failed: {e}")
            raise
    
    def get_all_projects(self) -> List[Project]:
        """Get all cached projects."""
        with self._cache_lock:
            return list(self._projects_cache.values())
    
    def get_project(self, project_id: str) -> Optional[Project]:
        """Get project by ID from cache."""
        with self._cache_lock:
            return self._projects_cache.get(project_id)
    
    def get_project_calendar(self, project_id: str) -> Optional[str]:
        """Get cached calendar data for project."""
        with self._cache_lock:
            return self._calendars_cache.get(project_id)
    
    def get_project_tasks(self, project_id: str) -> List[Task]:
        """Get tasks for a project."""
        project = self.get_project(project_id)
        # Return all tasks, not just active ones - CalDAV clients may want to see completed tasks too
        return project.tasks if project else []
    
    def get_task(self, project_id: str, task_id: str) -> Optional[Task]:
        """Get specific task from project."""
        project = self.get_project(project_id)
        if not project:
            return None
            
        for task in project.tasks:
            if task.id == task_id:
                return task
        return None
    
    def is_cache_fresh(self, max_age_minutes: int = 10) -> bool:
        """Check if cache is fresh."""
        if not self._last_sync:
            return False
        return datetime.now(timezone.utc) - self._last_sync < timedelta(minutes=max_age_minutes)
    
    def get_last_sync_time(self) -> Optional[datetime]:
        """Get last synchronization time."""
        return self._last_sync


class CalDAVService:
    """Service for CalDAV protocol operations."""
    
    def __init__(
        self,
        data_sync_service: DataSyncService,
        calendar_repository: CalendarRepository,
        config
    ):
        self.data_sync = data_sync_service
        self.calendar_repository = calendar_repository
        self.config = config
        self.logger = logging.getLogger(__name__)
    
    async def get_calendars(self) -> List[Calendar]:
        """Get all available calendars (projects)."""
        projects = self.data_sync.get_all_projects()
        
        calendars = []
        for project in projects:
            calendar = Calendar(
                id=project.id,
                name=project.name,
                description=project.description,
                color=self.get_calendar_color(project.id),
                project=project
            )
            calendars.append(calendar)
            
        return calendars
    
    async def get_calendar(self, calendar_id: str) -> Optional[Calendar]:
        """Get specific calendar by ID."""
        project = self.data_sync.get_project(calendar_id)
        if not project:
            return None
            
        return Calendar(
            id=project.id,
            name=project.name,
            description=project.description,
            color=self.get_calendar_color(project.id),
            project=project
        )
    
    async def get_calendar_events(self, calendar_id: str) -> List[Task]:
        """Get all events (tasks) in a calendar."""
        return self.data_sync.get_project_tasks(calendar_id)
    
    async def get_event(self, calendar_id: str, event_id: str) -> Optional[Task]:
        """Get specific event (task) from calendar."""
        return self.data_sync.get_task(calendar_id, event_id)
    
    async def get_calendar_data(self, calendar_id: str) -> Optional[str]:
        """Get iCalendar data for entire calendar."""
        return self.data_sync.get_project_calendar(calendar_id)
    
    async def get_event_data(self, calendar_id: str, event_id: str) -> Optional[str]:
        """Get iCalendar data for specific event."""
        project = self.data_sync.get_project(calendar_id)
        task = self.data_sync.get_task(calendar_id, event_id)
        
        if not project or not task:
            return None
            
        return await self.calendar_repository.get_task_calendar_data(task, project)
    
    def get_calendar_color(self, calendar_id: str) -> str:
        """Get color for specific calendar."""
        # Check if color is configured for this specific calendar
        if calendar_id in self.config.caldav.calendar_colors:
            return self.config.caldav.calendar_colors[calendar_id]
        
        # Use default color rotation based on calendar ID
        calendar_index = hash(calendar_id) % len(self.config.caldav.default_colors)
        return self.config.caldav.default_colors[calendar_index]
    
    def get_etag(self, calendar_id: str, event_id: Optional[str] = None) -> str:
        """Generate ETag for calendar or event."""
        if event_id:
            task = self.data_sync.get_task(calendar_id, event_id)
            if task and task.modified_at:
                return f'"{int(task.modified_at.timestamp())}"'
            # Task not found - might be deleted, return a special ETag to force refresh
            return f'"deleted-{int(datetime.now(timezone.utc).timestamp())}"'
        else:
            project = self.data_sync.get_project(calendar_id)
            if project:
                # Calculate CTag based on:
                # 1. Most recent task modification time
                # 2. Last sync time (to detect deletions)
                # 3. Number of tasks (change in count affects CTag)
                latest_timestamp = 0
                
                # Check project modification time
                if project.modified_at:
                    latest_timestamp = max(latest_timestamp, int(project.modified_at.timestamp()))
                
                # Check all task modification times
                for task in project.tasks:
                    if task.modified_at:
                        latest_timestamp = max(latest_timestamp, int(task.modified_at.timestamp()))
                
                # Include last sync time to detect deletions
                last_sync = self.data_sync.get_last_sync_time()
                if last_sync:
                    latest_timestamp = max(latest_timestamp, int(last_sync.timestamp()))
                
                # Include task count in hash to detect additions/deletions
                task_count_hash = hash(len(project.tasks)) % 1000
                
                if latest_timestamp > 0:
                    return f'"{latest_timestamp}-{task_count_hash}"'
                
                # Fallback: use current time with task count
                from datetime import datetime, timezone
                return f'"{int(datetime.now(timezone.utc).timestamp())}-{task_count_hash}"'
            return '"0"'